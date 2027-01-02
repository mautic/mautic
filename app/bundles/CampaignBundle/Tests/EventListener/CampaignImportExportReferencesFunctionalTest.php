<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\EventListener;

use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\Lead as CampaignLead;
use Mautic\CategoryBundle\Entity\Category;
use Mautic\CoreBundle\Event\EntityExportEvent;
use Mautic\CoreBundle\Event\EntityImportEvent;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\DynamicContentBundle\Entity\DynamicContent;
use Mautic\EmailBundle\Entity\Email;
use Mautic\FormBundle\Entity\Action;
use Mautic\FormBundle\Entity\Field;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Exception\InvalidImportAliasException;
use Mautic\FormBundle\Model\FormModel;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\Tag;
use Mautic\LeadBundle\Model\CompanyModel;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\PageBundle\Entity\Page;
use Mautic\PointBundle\Entity\Group;
use Mautic\StageBundle\Entity\Stage;
use MauticPlugin\GrapesJsBuilderBundle\Entity\GrapesJsBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Ramsey\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Imports an exported campaign as another instance would: the entities get new IDs,
 * while unrelated entities with the old IDs exist there.
 */
final class CampaignImportExportReferencesFunctionalTest extends MauticMysqlTestCase
{
    // Importing forms creates their results tables, which ends the transaction
    protected $useCleanupRollback = false;

    public function testImportedEventsReferToTheImportedEntities(): void
    {
        $pages    = [$this->createPage('One'), $this->createPage('Two')];
        $forms    = [$this->createForm('One'), $this->createForm('Two')];
        $segments = [$this->createSegment('One'), $this->createSegment('Two')];
        $group    = $this->createPointGroup();
        $email    = $this->createEmail();
        $dwc      = $this->createDynamicContent();

        $campaign = $this->createCampaign([
            'form.submit'        => ['decision', ['forms' => [$forms[0]->getId(), $forms[1]->getId()]]],
            'page.pagehit'       => ['decision', ['pages' => [$pages[0]->getId(), $pages[1]->getId()]]],
            'dwc.decision'       => ['decision', ['dynamicContent' => $dwc->getId()], 'dynamicContent', $dwc->getId()],
            'lead.pageHit'       => ['condition', ['page' => $pages[1]->getId()]],
            'lead.points'        => ['condition', ['operator' => 'gt', 'score' => 5, 'group' => $group->getId()]],
            'lead.segments'      => ['condition', ['segments' => [$segments[0]->getId()]]],
            'form.field_value'   => ['condition', ['form' => $forms[1]->getId(), 'field' => 'email', 'operator' => '=', 'value' => 'a']],
            'lead.changepoints'  => ['action', ['points' => 5, 'group' => $group->getId()]],
            'lead.changelist'    => ['action', ['addToLists' => [$segments[0]->getId()], 'removeFromLists' => [$segments[1]->getId()]]],
            'email.send.to.user' => ['action', ['useremail' => ['email' => $email->getId()], 'user_id' => [1]]],
        ]);

        $newIds = $this->importAsAnotherInstance($this->exportCampaign($campaign));

        $events = $this->getImportedEvents($newIds[Campaign::ENTITY_NAME][$campaign->getId()]);

        $newPage    = fn (Page $page): int => $newIds[Page::ENTITY_NAME][$page->getId()];
        $newForm    = fn (Form $form): int => $newIds[Form::ENTITY_NAME][$form->getId()];
        $newSegment = fn (LeadList $list): int => $newIds[LeadList::ENTITY_NAME][$list->getId()];
        $newGroup   = $newIds[Group::ENTITY_NAME][$group->getId()];

        $this->assertReference([$newForm($forms[0]), $newForm($forms[1])], $events['form.submit'], 'forms');
        $this->assertReference([$newPage($pages[0]), $newPage($pages[1])], $events['page.pagehit'], 'pages');
        $this->assertReference($newIds[DynamicContent::ENTITY_NAME][$dwc->getId()], $events['dwc.decision'], 'dynamicContent');
        $this->assertSame($newIds[DynamicContent::ENTITY_NAME][$dwc->getId()], (int) $events['dwc.decision']->getChannelId());
        $this->assertReference($newPage($pages[1]), $events['lead.pageHit'], 'page');
        $this->assertReference($newGroup, $events['lead.points'], 'group');
        $this->assertReference([$newSegment($segments[0])], $events['lead.segments'], 'segments');
        $this->assertReference($newForm($forms[1]), $events['form.field_value'], 'form');
        $this->assertReference($newGroup, $events['lead.changepoints'], 'group');
        $this->assertReference([$newSegment($segments[0])], $events['lead.changelist'], 'addToLists');
        $this->assertReference([$newSegment($segments[1])], $events['lead.changelist'], 'removeFromLists');
        $this->assertSame($newIds[Email::ENTITY_NAME][$email->getId()], $events['email.send.to.user']->getProperties()['useremail']['email']);
    }

    public function testImportRemovesReferencesToEntitiesThatWereNotImported(): void
    {
        $segments = [$this->createSegment('One'), $this->createSegment('Two')];

        $campaign = $this->createCampaign([
            'lead.changelist' => ['action', ['addToLists' => [$segments[0]->getId(), $segments[1]->getId()], 'removeFromLists' => []]],
        ]);

        $export = $this->exportCampaign($campaign);
        // The second segment is missing from the export, so the old ID would point to whatever segment has it
        $export[LeadList::ENTITY_NAME] = array_values(array_filter(
            $export[LeadList::ENTITY_NAME],
            fn (array $segment): bool => $segment['id'] === $segments[0]->getId()
        ));

        $newIds = $this->importAsAnotherInstance($export);
        $events = $this->getImportedEvents($newIds[Campaign::ENTITY_NAME][$campaign->getId()]);

        $this->assertReference([$newIds[LeadList::ENTITY_NAME][$segments[0]->getId()]], $events['lead.changelist'], 'addToLists');
    }

    public function testImportFindsTheEntitiesThatAreNotExportedByUuidAndRemovesTheOthers(): void
    {
        $sameStage      = $this->createStage('Same');
        $unrelatedStage = $this->createStage('Unrelated');
        $otherCampaign  = $this->createCampaign([]);

        $campaign = $this->createCampaign([
            'stage.change'           => ['action', ['stage' => $sameStage->getId()]],
            'lead.stages'            => ['condition', ['stages' => [$sameStage->getId(), $unrelatedStage->getId()]]],
            'campaign.addremovelead' => ['action', ['addTo' => [$otherCampaign->getId()], 'removeFrom' => ['this']]],
            'lead.changeowner'       => ['action', ['owner' => 1]],
            'lead.owner'             => ['condition', ['owner' => [1, 2]]],
            'lead.addtocompany'      => ['action', ['company' => 1]],
        ]);

        $export = $this->exportCampaign($campaign);
        // A shared campaign must not carry the email addresses of the users
        $this->assertStringNotContainsString('@yoursite.com', (string) json_encode($export));
        // On the target, the stage with the old ID is another stage
        $this->connection->executeStatement('UPDATE '.MAUTIC_TABLE_PREFIX.'stages SET uuid = ? WHERE id = ?', [Uuid::uuid4()->toString(), $unrelatedStage->getId()]);

        $newIds = $this->importAsAnotherInstance($export);
        $events = $this->getImportedEvents($newIds[Campaign::ENTITY_NAME][$campaign->getId()]);

        $this->assertReference($sameStage->getId(), $events['stage.change'], 'stage');
        $this->assertReference([$sameStage->getId()], $events['lead.stages'], 'stages');
        $this->assertReference([$otherCampaign->getId()], $events['campaign.addremovelead'], 'addTo');
        $this->assertReference(['this'], $events['campaign.addremovelead'], 'removeFrom');
        // Users cannot be identified on another instance, and the company with the old ID does not exist
        $this->assertReference(null, $events['lead.changeowner'], 'owner');
        $this->assertReference([], $events['lead.owner'], 'owner');
        $this->assertReference(null, $events['lead.addtocompany'], 'company');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function companyNameProvider(): iterable
    {
        yield 'a regular name' => ['Imported company'];
        yield 'a company named "0"' => ['0'];
    }

    #[DataProvider('companyNameProvider')]
    public function testImportFindsTheCompanyByNameOrCreatesIt(string $companyName): void
    {
        $companyModel = self::getContainer()->get(CompanyModel::class);
        $company      = new Company();
        $companyModel->setFieldValues($company, ['companyname' => $companyName], true);
        $companyModel->saveEntity($company);

        $campaign = $this->createCampaign([
            'lead.addtocompany' => ['action', ['company' => $company->getId()]],
        ]);
        $export = $this->exportCampaign($campaign);

        $newIds = $this->importAsAnotherInstance($export);
        $events = $this->getImportedEvents($newIds[Campaign::ENTITY_NAME][$campaign->getId()]);
        $this->assertReference($company->getId(), $events['lead.addtocompany'], 'company');

        // On a target without the company, the import creates it
        $this->connection->executeStatement('UPDATE '.MAUTIC_TABLE_PREFIX.'companies SET companyname = ? WHERE id = ?', ['Renamed company', $company->getId()]);

        $newIds    = $this->importAsAnotherInstance($export);
        $events    = $this->getImportedEvents($newIds[Campaign::ENTITY_NAME][$campaign->getId()]);
        $companyId = $events['lead.addtocompany']->getProperties()['company'];
        $this->assertIsInt($companyId);
        $this->assertNotSame($company->getId(), $companyId);
        $this->assertSame($companyName, $companyModel->getEntity($companyId)->getName());
    }

    public function testImportedFormActionsReferToTheImportedEntities(): void
    {
        $form    = $this->createForm('Actions');
        $segment = $this->createSegment('Form action');
        $group   = $this->createPointGroup();
        // The email leads back to the form through its unsubscribe form
        $email   = $this->createEmail();
        $email->setUnsubscribeForm($form);
        $this->save($email);

        $this->addFormAction($form, 'email.send.lead', ['email' => $email->getId()]);
        $this->addFormAction($form, 'lead.changelist', ['addToLists' => [$segment->getId()], 'removeFromLists' => []]);
        $this->addFormAction($form, 'lead.changetags', ['add_tags' => ['form-action-tag', '2027'], 'remove_tags' => []]);
        $this->addFormAction($form, 'lead.pointschange', ['operator' => 'plus', 'points' => 3, 'group' => $group->getId()]);
        $this->addFormAction($form, 'email.send.user', ['useremail' => ['email' => $email->getId()], 'user_id' => [1]]);

        $campaign = $this->createCampaign([
            'form.submit' => ['decision', ['forms' => [$form->getId()]]],
        ]);

        $newIds  = $this->importAsAnotherInstance($this->exportCampaign($campaign));
        $newForm = $this->em->find(Form::class, $newIds[Form::ENTITY_NAME][$form->getId()]);
        $this->assertInstanceOf(Form::class, $newForm);

        $actions = [];
        foreach ($newForm->getActions() as $action) {
            $actions[$action->getType()] = $action->getProperties();
        }

        $this->assertSame($newIds[Email::ENTITY_NAME][$email->getId()], $actions['email.send.lead']['email']);
        $this->assertSame([$newIds[LeadList::ENTITY_NAME][$segment->getId()]], $actions['lead.changelist']['addToLists']);
        $this->assertSame(['form-action-tag', '2027'], $actions['lead.changetags']['add_tags']);
        $this->assertInstanceOf(Tag::class, $this->em->getRepository(Tag::class)->findOneBy(['tag' => 'form-action-tag']));
        $this->assertInstanceOf(Tag::class, $this->em->getRepository(Tag::class)->findOneBy(['tag' => '2027']));
        $this->assertSame($newIds[Group::ENTITY_NAME][$group->getId()], $actions['lead.pointschange']['group']);
        $this->assertSame(['email' => $newIds[Email::ENTITY_NAME][$email->getId()]], $actions['email.send.user']['useremail']);
        $this->assertSame([], $actions['email.send.user']['user_id']);

        // The form page shows the actions with their emails
        $this->client->request('GET', '/s/forms/view/'.$newForm->getId());
        $this->assertResponseIsSuccessful();
    }

    #[TestWith(['is_published'])]
    #[TestWith(['isPublished'])]
    public function testCampaignImportPreservesExistingSegmentFiltersAndPublication(string $publicationKey): void
    {
        $segment = $this->createSegment('Owned');
        $segment->setFilters([$this->segmentFilter('owner_id', 5)]);
        $segment->setIsPublished(false);
        $this->save($segment);
        $export = $this->exportCampaign($this->createCampaign([
            'lead.segments' => ['condition', ['segments' => [$segment->getId()]]],
        ]));

        unset($export[LeadList::ENTITY_NAME][0]['is_published']);
        $export[LeadList::ENTITY_NAME][0][$publicationKey] = false;

        $segment->setFilters([$this->segmentFilter('owner_id', 7)]);
        $segment->setIsPublished(true);
        $this->save($segment);
        $filters = $segment->getFilters();
        $this->em->clear();

        $event = new EntityImportEvent(Campaign::ENTITY_NAME, $export, null);
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch($event);
        $this->assertSame([$segment->getId()], $event->getStatus()[EntityImportEvent::UPDATE][LeadList::ENTITY_NAME]['ids']);
        $this->em->clear();

        $updated = $this->em->find(LeadList::class, $segment->getId());
        $this->assertInstanceOf(LeadList::class, $updated);
        $this->assertTrue($updated->getIsPublished());
        $this->assertSame($filters, $updated->getFilters());
    }

    public function testImportedSegmentFiltersReferToTheImportedEntities(): void
    {
        $member = $this->createSegment('Member');
        $email  = $this->createEmail();
        $tag    = $this->save(new Tag('segment-filter-tag'));
        $zeroTag = $this->save(new Tag('0'));

        $segment = $this->createSegment('Filtered');
        $segment->setFilters([
            $this->segmentFilter('leadlist', [$member->getId()]),
            $this->segmentFilter('lead_email_received', [$email->getId()]),
            $this->segmentFilter('tags', [$tag->getId()]),
            $this->segmentFilter('tags', [$zeroTag->getId()]),
        ]);
        $this->save($segment);

        $byCategory = $this->createSegment('Category');
        $byCategory->setFilters([$this->segmentFilter('globalcategory', [999999])]);
        $this->save($byCategory);

        $category = new Category();
        $category->setTitle('Known category');
        $category->setAlias('known-category');
        $category->setBundle('global');
        $this->save($category);
        $byKnownCategory = $this->createSegment('Known category');
        $byKnownCategory->setFilters([$this->segmentFilter('globalcategory', [$category->getId()])]);
        $this->save($byKnownCategory);
        $bySomeCategories = $this->createSegment('Some categories');
        $bySomeCategories->setFilters([$this->segmentFilter('globalcategory', [$category->getId(), 999999])]);
        $this->save($bySomeCategories);

        $campaign = $this->createCampaign([
            'lead.segments' => ['condition', ['segments' => [$segment->getId(), $byCategory->getId(), $byKnownCategory->getId(), $bySomeCategories->getId()]]],
        ]);
        $export = $this->exportCampaign($campaign);

        // On the target, the tags do not exist
        $this->connection->executeStatement('DELETE FROM '.MAUTIC_TABLE_PREFIX.'lead_tags WHERE id IN (?, ?)', [$tag->getId(), $zeroTag->getId()]);

        $newIds = $this->importAsAnotherInstance($export);

        $imported = $this->em->find(LeadList::class, $newIds[LeadList::ENTITY_NAME][$segment->getId()]);
        $newTag   = $this->em->getRepository(Tag::class)->findOneBy(['tag' => 'segment-filter-tag']);
        $this->assertInstanceOf(Tag::class, $newTag);
        $newZeroTag = $this->em->getRepository(Tag::class)->findOneBy(['tag' => '0']);
        $this->assertInstanceOf(Tag::class, $newZeroTag);
        $this->assertInstanceOf(LeadList::class, $imported);

        $values = array_map(static fn (array $filter): mixed => $filter['properties']['filter'], $imported->getFilters());
        $this->assertSame([
            [$newIds[LeadList::ENTITY_NAME][$member->getId()]],
            [$newIds[Email::ENTITY_NAME][$email->getId()]],
            [$newTag->getId()],
            [$newZeroTag->getId()],
        ], $values);
        $this->assertTrue($imported->getIsPublished());

        // A category that is not on this instance is removed, so the segment is not built with other rules
        $importedByCategory = $this->em->find(LeadList::class, $newIds[LeadList::ENTITY_NAME][$byCategory->getId()]);
        $this->assertInstanceOf(LeadList::class, $importedByCategory);
        $this->assertSame([], $importedByCategory->getFilters()[0]['properties']['filter']);
        $this->assertFalse($importedByCategory->getIsPublished());

        // A category that is here is found by its UUID
        $importedByKnownCategory = $this->em->find(LeadList::class, $newIds[LeadList::ENTITY_NAME][$byKnownCategory->getId()]);
        $this->assertInstanceOf(LeadList::class, $importedByKnownCategory);
        $this->assertSame([$category->getId()], $importedByKnownCategory->getFilters()[0]['properties']['filter']);
        $this->assertTrue($importedByKnownCategory->getIsPublished());

        // When only some of the categories are here, the segment keeps those but is unpublished too
        $importedBySomeCategories = $this->em->find(LeadList::class, $newIds[LeadList::ENTITY_NAME][$bySomeCategories->getId()]);
        $this->assertInstanceOf(LeadList::class, $importedBySomeCategories);
        $this->assertSame([$category->getId()], $importedBySomeCategories->getFilters()[0]['properties']['filter']);
        $this->assertFalse($importedBySomeCategories->getIsPublished());
    }

    public function testImportedEmailKeepsItsBuilderMjml(): void
    {
        $email = $this->createEmail();
        $mjml  = '<mjml><mj-body><mj-section><mj-column><mj-text>Builder email</mj-text></mj-column></mj-section></mj-body></mjml>';

        $grapesJsBuilder = new GrapesJsBuilder();
        $grapesJsBuilder->setEmail($email);
        $grapesJsBuilder->setCustomMjml($mjml);
        $this->save($grapesJsBuilder);

        $campaign = $this->createCampaign([
            'email.send' => ['action', ['email' => $email->getId()], 'email', $email->getId()],
        ]);

        $newIds = $this->importAsAnotherInstance($this->exportCampaign($campaign));

        // Without the MJML, the builder reads the email as HTML and breaks its layout
        $imported = $this->em->getRepository(GrapesJsBuilder::class)->findOneBy(['email' => $newIds[Email::ENTITY_NAME][$email->getId()]]);
        $this->assertInstanceOf(GrapesJsBuilder::class, $imported);
        $this->assertSame($mjml, $imported->getCustomMjml());
    }

    public function testImportCreatesTheTagsAndCustomFieldsTheEventsUse(): void
    {
        $this->dropColumns('leads', 'imported_custom');
        $field = new LeadField();
        $field->setLabel('Imported custom');
        $field->setAlias('imported_custom');
        $field->setType('text');
        $field->setObject('lead');
        self::getContainer()->get(FieldModel::class)->saveEntity($field);

        $campaign = $this->createCampaign([
            'lead.changetags'  => ['action', ['add_tags' => ['brand-new-tag', '2026'], 'remove_tags' => []]],
            'lead.updatelead'  => ['action', ['imported_custom' => 'value', 'firstname' => '']],
            'lead.field_value' => ['condition', ['field' => 'imported_custom', 'operator' => '=', 'value' => 'value']],
        ]);

        $export = $this->exportCampaign($campaign);
        $this->assertSame(['imported_custom'], array_column($export[LeadField::ENTITY_NAME] ?? [], 'alias'));

        $newIds = $this->importAsAnotherInstance($export);
        $events = $this->getImportedEvents($newIds[Campaign::ENTITY_NAME][$campaign->getId()]);

        $this->assertInstanceOf(Tag::class, $this->em->getRepository(Tag::class)->findOneBy(['tag' => 'brand-new-tag']));
        // A tag named like a number is still a name, not an ID
        $this->assertInstanceOf(Tag::class, $this->em->getRepository(Tag::class)->findOneBy(['tag' => '2026']));
        $this->assertReference(['brand-new-tag', '2026'], $events['lead.changetags'], 'add_tags');

        // The imported field gets another alias next to the existing one with the same alias
        $importedAlias = $this->em->find(LeadField::class, $newIds[LeadField::ENTITY_NAME][(int) $field->getId()])->getAlias();
        $this->assertNotSame('imported_custom', $importedAlias);
        $this->assertReference($importedAlias, $events['lead.field_value'], 'field');
        $this->assertSame([$importedAlias => 'value', 'firstname' => ''], $events['lead.updatelead']->getProperties()['properties']);

        // Field lists are keyed by label, so the imported field needs its own label to be selectable in the event forms
        $fieldList = self::getContainer()->get(FieldModel::class)->getFieldList(false);
        $this->assertSame('Imported custom', $fieldList['imported_custom']);
        $this->assertSame("Imported custom ({$importedAlias})", $fieldList[$importedAlias]);
    }

    /**
     * Checks that the events still use the imported field after the same file is imported again.
     */
    public function testSecondImportKeepsTheEventsOnTheImportedField(): void
    {
        $this->dropColumns('leads', 'imported_twice');
        $field = new LeadField();
        $field->setLabel('Imported twice');
        $field->setAlias('imported_twice');
        $field->setType('text');
        $field->setObject('lead');
        self::getContainer()->get(FieldModel::class)->saveEntity($field);

        $campaign = $this->createCampaign([
            'lead.updatelead'  => ['action', ['imported_twice' => 'value']],
            'lead.field_value' => ['condition', ['field' => 'imported_twice', 'operator' => '=', 'value' => 'value']],
        ]);
        $export                                     = $this->exportCampaign($campaign);
        $export[LeadField::ENTITY_NAME][0]['uuid'] = Uuid::uuid4()->toString();

        foreach (['first', 'second'] as $import) {
            self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new EntityImportEvent(Campaign::ENTITY_NAME, $export, null));
            $this->em->clear();

            $events = $this->getImportedEvents($campaign->getId());
            $this->assertSame('imported_twice_1', $events['lead.field_value']->getProperties()['properties']['field'], $import);
            $this->assertSame(['imported_twice_1' => 'value'], $events['lead.updatelead']->getProperties()['properties'], $import);
        }
    }

    public function testImportedFormCanBeSubmitted(): void
    {
        $form = $this->createFormWithEmailField('Form Submitted', 'formsubmitted');

        $campaign = $this->createCampaign([
            'form.submit' => ['decision', ['forms' => [$form->getId()]]],
        ]);

        $newIds  = $this->importAsAnotherInstance($this->exportCampaign($campaign));
        $newForm = $this->em->find(Form::class, $newIds[Form::ENTITY_NAME][$form->getId()]);
        $this->assertInstanceOf(Form::class, $newForm);

        // The form is imported before its fields, the results table still needs their columns
        $table   = MAUTIC_TABLE_PREFIX.'form_results_'.$newForm->getId().'_'.$newForm->getAlias();
        $columns = $this->connection->fetchFirstColumn('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
        $this->assertContains('email', $columns);

        // The cached form HTML is built before the fields are imported, so the public page needs it rebuilt
        $crawler = $this->client->request('GET', '/form/'.$newForm->getId());
        $this->assertCount(1, $crawler->filter('input[name="mauticform[email]"]'));
        $this->assertSame((string) $newForm->getId(), $crawler->filter('input[name="mauticform[formId]"]')->attr('value'));

        $this->client->request('POST', '/form/submit?formId='.$newForm->getId(), ['mauticform' => [
            'formId'    => $newForm->getId(),
            'formName'  => $newForm->getAlias(),
            'return'    => '',
            'messenger' => 1,
            'email'     => 'imported@example.com',
        ]], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $this->assertResponseIsSuccessful();
        $this->assertSame('imported@example.com', $this->connection->fetchOne("SELECT email FROM {$table}"));
    }

    /**
     * The aliases become the name of the form results table and its columns.
     */
    #[DataProvider('craftedAliasProvider')]
    public function testImportWithACraftedAliasIsRejectedBeforeAnythingIsSaved(string $entityName, string $alias): void
    {
        $form     = $this->createFormWithEmailField('Crafted', 'crafted');
        $campaign = $this->createCampaign([
            'form.submit' => ['decision', ['forms' => [$form->getId()]]],
        ]);
        $export = $this->exportCampaign($campaign);

        $uuids = [];
        foreach ([Campaign::ENTITY_NAME, Form::ENTITY_NAME, Field::ENTITY_NAME] as $exportedName) {
            $this->assertNotEmpty($export[$exportedName]);
            foreach ($export[$exportedName] as &$entity) {
                $entity['uuid']         = Uuid::uuid4()->toString();
                $uuids[$exportedName][] = $entity['uuid'];
            }
            unset($entity);
        }
        $export[$entityName][0]['alias'] = $alias;

        $countTables = fn (): int => (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ?',
            [MAUTIC_TABLE_PREFIX.'form_results_%']
        );
        $countColumns = fn (): int => (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = ?',
            ['review_extra']
        );
        $tables  = $countTables();
        $columns = $countColumns();

        try {
            self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new EntityImportEvent(Campaign::ENTITY_NAME, $export, null));
            $this->fail('The import with a crafted alias was not rejected.');
        } catch (InvalidImportAliasException $e) {
            $this->assertStringContainsString($alias, $e->getMessage());
        }

        $this->em->clear();
        foreach ([Campaign::ENTITY_NAME => Campaign::class, Form::ENTITY_NAME => Form::class, Field::ENTITY_NAME => Field::class] as $exportedName => $class) {
            foreach ($uuids[$exportedName] as $uuid) {
                $this->assertNull($this->em->getRepository($class)->findOneBy(['uuid' => $uuid]), "{$exportedName} was saved");
            }
        }
        $this->assertSame($tables, $countTables(), 'A form results table was created');
        $this->assertSame($columns, $countColumns(), 'The crafted alias added a column');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function craftedAliasProvider(): iterable
    {
        yield 'field alias adding a column' => [Field::ENTITY_NAME, 'review_field LONGTEXT, ADD review_extra'];
        yield 'form alias changing the table' => [Form::ENTITY_NAME, 'x (review_extra TEXT); --'];
    }

    public function testImportedCampaignRunsItsActionsOnTheImportedEntities(): void
    {
        $this->dropColumns('leads', 'run_custom');
        $field = new LeadField();
        $field->setLabel('Run custom');
        $field->setAlias('run_custom');
        $field->setType('text');
        $field->setObject('lead');
        self::getContainer()->get(FieldModel::class)->saveEntity($field);

        $segment       = $this->createSegment('Run');
        $group         = $this->createPointGroup();
        $stage         = $this->createStage('Run');
        $otherCampaign = $this->createCampaign([]);

        $campaign = $this->createCampaign([
            'lead.changelist'        => ['action', ['addToLists' => [$segment->getId()], 'removeFromLists' => []]],
            'lead.changepoints'      => ['action', ['points' => 5, 'group' => $group->getId()]],
            'lead.changetags'        => ['action', ['add_tags' => ['run-tag'], 'remove_tags' => []]],
            'stage.change'           => ['action', ['stage' => $stage->getId()]],
            'lead.updatelead'        => ['action', ['run_custom' => 'done']],
            'campaign.addremovelead' => ['action', ['addTo' => [$otherCampaign->getId()], 'removeFrom' => []]],
        ]);

        $newIds = $this->importAsAnotherInstance($this->exportCampaign($campaign));

        $importedCampaign = $this->em->find(Campaign::class, $newIds[Campaign::ENTITY_NAME][$campaign->getId()]);
        $this->assertInstanceOf(Campaign::class, $importedCampaign);
        $importedCampaign->setIsPublished(true);
        $contact = new Lead();
        $contact->setEmail('runner@example.com');
        $this->em->persist($contact);
        $campaignContact = new CampaignLead();
        $campaignContact->setCampaign($importedCampaign);
        $campaignContact->setLead($contact);
        $campaignContact->setDateAdded(new \DateTime());
        $this->em->persist($campaignContact);
        $this->em->flush();
        $contactId = $contact->getId();

        $output = $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $importedCampaign->getId()])->getDisplay();
        $this->assertStringContainsString('6 total events were executed', $output);

        $prefix = MAUTIC_TABLE_PREFIX;

        // The actions use the imported segment and point group, not the ones with the old IDs
        $segments = $this->connection->fetchFirstColumn("SELECT leadlist_id FROM {$prefix}lead_lists_leads WHERE lead_id = ? AND manually_removed = 0", [$contactId]);
        $this->assertSame([(string) $newIds[LeadList::ENTITY_NAME][$segment->getId()]], array_map(strval(...), $segments));
        $scores = $this->connection->fetchAllKeyValue("SELECT group_id, score FROM {$prefix}point_group_contact_score WHERE contact_id = ?", [$contactId]);
        $this->assertSame([$newIds[Group::ENTITY_NAME][$group->getId()] => 5], array_map(intval(...), $scores));

        $tags = $this->connection->fetchFirstColumn("SELECT t.tag FROM {$prefix}lead_tags t JOIN {$prefix}lead_tags_xref x ON x.tag_id = t.id WHERE x.lead_id = ?", [$contactId]);
        $this->assertSame(['run-tag'], $tags);

        // The stage and the other campaign are found by UUID on this instance
        $contactRow = $this->connection->fetchAssociative("SELECT * FROM {$prefix}leads WHERE id = ?", [$contactId]);
        $this->assertSame((string) $stage->getId(), (string) $contactRow['stage_id']);
        $this->assertTrue((bool) $this->connection->fetchOne("SELECT 1 FROM {$prefix}campaign_leads WHERE lead_id = ? AND campaign_id = ? AND manually_removed = 0", [$contactId, $otherCampaign->getId()]));

        // The imported custom field got another alias next to the existing one
        $importedAlias = $this->em->find(LeadField::class, $newIds[LeadField::ENTITY_NAME][(int) $field->getId()])->getAlias();
        $this->assertSame('done', $contactRow[$importedAlias]);
        $this->assertNull($contactRow['run_custom']);
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function addFormAction(Form $form, string $type, array $properties): void
    {
        $action = new Action();
        $action->setName($type);
        $action->setType($type);
        $action->setOrder(count($form->getActions()) + 1);
        $action->setProperties($properties);
        $action->setForm($form);
        $form->addAction($type, $action);
        $this->save($action);
    }

    /**
     * @param int|list<int> $value
     *
     * @return array<string, mixed>
     */
    private function segmentFilter(string $field, int|array $value): array
    {
        return [
            'glue'       => 'and',
            'field'      => $field,
            'object'     => 'lead',
            'type'       => $field,
            'operator'   => 'in',
            'properties' => ['filter' => $value],
        ];
    }

    /**
     * Columns survive the database reset between test runs.
     */
    private function dropColumns(string $table, string $prefix): void
    {
        $table = MAUTIC_TABLE_PREFIX.$table;
        foreach ($this->connection->fetchFirstColumn('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME LIKE ?', [$table, $prefix.'%']) as $column) {
            $this->connection->executeStatement("ALTER TABLE {$table} DROP COLUMN {$column}");
        }
    }

    /**
     * @param int|list<int|string>|string|null $expected
     */
    private function assertReference(int|array|string|null $expected, Event $event, string $property): void
    {
        $properties = $event->getProperties();

        $this->assertSame($expected, $properties[$property], $event->getType());
        $this->assertSame($expected, $properties['properties'][$property], $event->getType());
    }

    /**
     * @return array<string, mixed>
     */
    private function exportCampaign(Campaign $campaign): array
    {
        $event = new EntityExportEvent(Campaign::ENTITY_NAME, (int) $campaign->getId());
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch($event);

        // The export is shared as JSON
        return json_decode((string) json_encode($event->getEntities()), true);
    }

    /**
     * Gives every exported entity a new UUID, so the import creates them with new IDs next to the original ones.
     *
     * @param array<string, mixed> $export
     *
     * @return array<string, array<int, int>> the new IDs by the original IDs per entity name
     */
    private function importAsAnotherInstance(array $export): array
    {
        $uuids = [];
        foreach ($export as $entityName => &$entities) {
            if ('dependencies' === $entityName) {
                continue;
            }
            foreach ($entities as &$entity) {
                if (isset($entity['uuid'], $entity['id'])) {
                    $entity['uuid']                         = Uuid::uuid4()->toString();
                    $uuids[$entityName][(int) $entity['id']] = $entity['uuid'];
                }
            }
            unset($entity);
        }
        unset($entities);

        $event = new EntityImportEvent(Campaign::ENTITY_NAME, $export, null);
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch($event);
        $this->assertEmpty($event->getStatus()[EntityImportEvent::ERRORS] ?? []);
        $this->em->clear();

        $classes = [
            Campaign::ENTITY_NAME       => Campaign::class,
            DynamicContent::ENTITY_NAME => DynamicContent::class,
            Email::ENTITY_NAME          => Email::class,
            Form::ENTITY_NAME           => Form::class,
            Group::ENTITY_NAME          => Group::class,
            LeadField::ENTITY_NAME      => LeadField::class,
            LeadList::ENTITY_NAME       => LeadList::class,
            Page::ENTITY_NAME           => Page::class,
        ];

        $newIds = [];
        foreach ($uuids as $entityName => $uuidsById) {
            if (!isset($classes[$entityName])) {
                continue;
            }
            foreach ($uuidsById as $originalId => $uuid) {
                $imported = $this->em->getRepository($classes[$entityName])->findOneBy(['uuid' => $uuid]);
                $this->assertNotNull($imported, "{$entityName} {$originalId} was not imported");
                $this->assertNotSame($originalId, $imported->getId());
                $newIds[$entityName][$originalId] = (int) $imported->getId();
            }
        }

        return $newIds;
    }

    /**
     * @return array<string, Event>
     */
    private function getImportedEvents(int $campaignId): array
    {
        $events = [];
        foreach ($this->em->getRepository(Event::class)->findBy(['campaign' => $campaignId]) as $event) {
            $events[$event->getType()] = $event;
        }

        return $events;
    }

    /**
     * @param array<string, array{0: string, 1: array<string, mixed>, 2?: string, 3?: int}> $events
     */
    private function createCampaign(array $events): Campaign
    {
        $campaign = new Campaign();
        $campaign->setName('Exported campaign');
        $this->em->persist($campaign);

        $order = 0;
        foreach ($events as $type => $config) {
            [$eventType, $values] = $config;

            $event = new Event();
            $event->setCampaign($campaign);
            $event->setName($type);
            $event->setType($type);
            $event->setEventType($eventType);
            $event->setOrder(++$order);
            // The builder stores the values both at the top level and under "properties"
            $event->setProperties($values + ['properties' => $values]);
            if (isset($config[2], $config[3])) {
                $event->setChannel($config[2]);
                $event->setChannelId($config[3]);
            }
            $campaign->addEvent($order, $event);
            $this->em->persist($event);
        }

        $this->em->flush();

        return $campaign;
    }

    private function createPage(string $name): Page
    {
        $page = new Page();
        $page->setTitle("Page {$name}");
        $page->setAlias('page-'.strtolower($name));
        $page->setTemplate('blank');
        $page->setCustomHtml('<html><body>Page</body></html>');

        return $this->save($page);
    }

    /**
     * A form with its results table, as the form builder saves it.
     */
    private function createFormWithEmailField(string $name, string $alias): Form
    {
        $form = new Form();
        $form->setName($name);
        $form->setAlias($alias);
        $form->setFormType('campaign');
        $field = new Field();
        $field->setForm($form);
        $field->setLabel('Email');
        $field->setAlias('email');
        $field->setType('email');
        $form->addField(0, $field);
        $formModel = self::getContainer()->get(FormModel::class);
        $formModel->saveEntity($form);
        $formModel->createTableSchema($form, true, true);

        return $form;
    }

    private function createForm(string $name): Form
    {
        $form = new Form();
        $form->setName("Form {$name}");
        $form->setAlias('form'.strtolower($name));
        $form->setFormType('campaign');

        return $this->save($form);
    }

    private function createSegment(string $name): LeadList
    {
        $segment = new LeadList();
        $segment->setName("Segment {$name}");
        $segment->setPublicName("Segment {$name}");
        $segment->setAlias('segment-'.strtolower($name));

        return $this->save($segment);
    }

    private function createStage(string $name): Stage
    {
        $stage = new Stage();
        $stage->setName("Stage {$name}");
        $stage->setWeight(0);

        return $this->save($stage);
    }

    private function createPointGroup(): Group
    {
        $group = new Group();
        $group->setName('Point group');

        return $this->save($group);
    }

    private function createEmail(): Email
    {
        $email = new Email();
        $email->setName('Email to user');
        $email->setSubject('Email to user');
        $email->setEmailType('template');
        $email->setCustomHtml('<html><body>Email</body></html>');

        return $this->save($email);
    }

    private function createDynamicContent(): DynamicContent
    {
        $dynamicContent = new DynamicContent();
        $dynamicContent->setName('Dynamic content');
        $dynamicContent->setContent('Content');
        $dynamicContent->setIsCampaignBased(true);

        return $this->save($dynamicContent);
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function save(object $entity): object
    {
        $this->em->persist($entity);
        $this->em->flush();

        return $entity;
    }
}
