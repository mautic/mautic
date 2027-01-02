<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Controller;

use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\Bundle\DoctrineBundle\Twig\DoctrineExtension;
use Doctrine\ORM\ORMException;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Entity\ListLead;
use Symfony\Component\HttpFoundation\Request;

final class LeadListSearchFunctionalTest extends MauticMysqlTestCase
{
    /**
     * @var mixed[]
     */
    protected array $clientOptions = ['debug' => true];

    /**
     * @noinspection SqlResolve
     */
    public function testSegmentSearch(): void
    {
        // create some leads
        $leadOne   = $this->createLead('one');
        $leadTwo   = $this->createLead('two');
        $leadThree = $this->createLead('three');
        $leadFour  = $this->createLead('four');
        $leadFive  = $this->createLead('five');
        $leadSix   = $this->createLead('six');
        $leadSeven = $this->createLead('seven');

        // add some leads in lists
        $listOne  = $this->createLeadList('first-list', [$leadTwo], $leadOne, $leadTwo, $leadThree);
        $listTwo  = $this->createLeadList('second-list', [], $leadOne, $leadFour, $leadFive, $leadSix);

        $this->em->flush();
        $this->em->clear();

        $this->client->enableProfiler();
        $prefix          = self::getContainer()->getParameter('mautic.db_table_prefix');
        $previousQueries = [];

        // non-existent segment search
        $this->assertSearchResult('segment%3AnonExistent', [], [$leadOne, $leadTwo, $leadThree, $leadFour, $leadFive, $leadSix, $leadSeven]);
        $this->assertQueries([
            "SELECT list.id FROM {$prefix}lead_lists list WHERE list.alias = 'nonexistent'",
            "SELECT COUNT(l.id) as count FROM {$prefix}leads l USE INDEX FOR JOIN ({$prefix}lead_date_added) WHERE (l.date_identified IS NOT NULL) AND (EXISTS(SELECT 1 FROM {$prefix}lead_lists_leads lla WHERE (l.id = lla.lead_id) AND (lla.manually_removed = 0) AND (lla.leadlist_id IN (0))))",
        ], $previousQueries);

        // first-list segment search
        $this->assertSearchResult('segment%3A'.$listOne->getAlias(), [$leadOne, $leadTwo, $leadThree], [$leadFour, $leadFive, $leadSix, $leadSeven]);
        $this->assertQueries([
            "SELECT list.id FROM {$prefix}lead_lists list WHERE list.alias = '{$listOne->getAlias()}'",
            "SELECT COUNT(l.id) as count FROM {$prefix}leads l USE INDEX FOR JOIN ({$prefix}lead_date_added) WHERE (l.date_identified IS NOT NULL) AND (EXISTS(SELECT 1 FROM {$prefix}lead_lists_leads lla WHERE (l.id = lla.lead_id) AND (lla.manually_removed = 0) AND (lla.leadlist_id IN ({$listOne->getId()}))))",
            "SELECT l.* FROM {$prefix}leads l USE INDEX FOR JOIN ({$prefix}lead_date_added) WHERE (l.date_identified IS NOT NULL) AND (EXISTS(SELECT 1 FROM {$prefix}lead_lists_leads lla WHERE (l.id = lla.lead_id) AND (lla.manually_removed = 0) AND (lla.leadlist_id IN ({$listOne->getId()})))) ORDER BY l.last_active DESC, l.id DESC LIMIT 30",
        ], $previousQueries);

        $this->assertSearchResult('!segment%3A'.$listOne->getAlias(), [$leadFour, $leadFive, $leadSix, $leadSeven], [$leadOne, $leadTwo, $leadThree]);
        $this->assertQueries([
            "SELECT list.id FROM {$prefix}lead_lists list WHERE list.alias = '{$listOne->getAlias()}'",
            "SELECT COUNT(l.id) as count FROM {$prefix}leads l USE INDEX FOR JOIN ({$prefix}lead_date_added) WHERE (l.date_identified IS NOT NULL) AND (NOT EXISTS(SELECT 1 FROM {$prefix}lead_lists_leads lla WHERE (l.id = lla.lead_id) AND (lla.manually_removed = 0) AND (lla.leadlist_id IN ({$listOne->getId()}))))",
            "SELECT l.* FROM {$prefix}leads l USE INDEX FOR JOIN ({$prefix}lead_date_added) WHERE (l.date_identified IS NOT NULL) AND (NOT EXISTS(SELECT 1 FROM {$prefix}lead_lists_leads lla WHERE (l.id = lla.lead_id) AND (lla.manually_removed = 0) AND (lla.leadlist_id IN ({$listOne->getId()})))) ORDER BY l.last_active DESC, l.id DESC LIMIT 30",
        ], $previousQueries);

        // second-list segment search
        $this->assertSearchResult('segment%3A'.$listTwo->getAlias(), [$leadOne, $leadFour, $leadFive, $leadSix], [$leadTwo, $leadThree, $leadSeven]);
        $this->assertQueries([
            "SELECT list.id FROM {$prefix}lead_lists list WHERE list.alias = '{$listTwo->getAlias()}'",
            "SELECT COUNT(l.id) as count FROM {$prefix}leads l USE INDEX FOR JOIN ({$prefix}lead_date_added) WHERE (l.date_identified IS NOT NULL) AND (EXISTS(SELECT 1 FROM {$prefix}lead_lists_leads lla WHERE (l.id = lla.lead_id) AND (lla.manually_removed = 0) AND (lla.leadlist_id IN ({$listTwo->getId()}))))",
            "SELECT l.* FROM {$prefix}leads l USE INDEX FOR JOIN ({$prefix}lead_date_added) WHERE (l.date_identified IS NOT NULL) AND (EXISTS(SELECT 1 FROM {$prefix}lead_lists_leads lla WHERE (l.id = lla.lead_id) AND (lla.manually_removed = 0) AND (lla.leadlist_id IN ({$listTwo->getId()})))) ORDER BY l.last_active DESC, l.id DESC LIMIT 30",
        ], $previousQueries);
        $this->assertSearchResult('!segment%3A'.$listTwo->getAlias(), [$leadTwo, $leadThree, $leadSeven], [$leadOne, $leadFour, $leadFive, $leadSix]);
        $this->assertQueries([
            "SELECT list.id FROM {$prefix}lead_lists list WHERE list.alias = '{$listTwo->getAlias()}'",
            "SELECT COUNT(l.id) as count FROM {$prefix}leads l USE INDEX FOR JOIN ({$prefix}lead_date_added) WHERE (l.date_identified IS NOT NULL) AND (NOT EXISTS(SELECT 1 FROM {$prefix}lead_lists_leads lla WHERE (l.id = lla.lead_id) AND (lla.manually_removed = 0) AND (lla.leadlist_id IN ({$listTwo->getId()}))))",
            "SELECT l.* FROM {$prefix}leads l USE INDEX FOR JOIN ({$prefix}lead_date_added) WHERE (l.date_identified IS NOT NULL) AND (NOT EXISTS(SELECT 1 FROM {$prefix}lead_lists_leads lla WHERE (l.id = lla.lead_id) AND (lla.manually_removed = 0) AND (lla.leadlist_id IN ({$listTwo->getId()})))) ORDER BY l.last_active DESC, l.id DESC LIMIT 30",
        ], $previousQueries);

        $this->assertSearchResult('is%3Aunsegmented', [$leadSeven], [$leadOne, $leadTwo, $leadThree, $leadFour, $leadFive, $leadSix]);
        $this->assertQueries([
            "SELECT COUNT(l.id) as count FROM {$prefix}leads l WHERE (l.date_identified IS NOT NULL) AND (NOT EXISTS(SELECT 1 FROM {$prefix}lead_lists_leads llu WHERE (l.id = llu.lead_id) AND (llu.manually_removed = 0)))",
            "SELECT l.* FROM {$prefix}leads l WHERE (l.date_identified IS NOT NULL) AND (NOT EXISTS(SELECT 1 FROM {$prefix}lead_lists_leads llu WHERE (l.id = llu.lead_id) AND (llu.manually_removed = 0))) ORDER BY l.last_active DESC, l.id DESC LIMIT 30",
        ], $previousQueries);

        $this->assertSearchResult('!is%3Aunsegmented', [$leadOne, $leadTwo, $leadThree, $leadFour, $leadFive, $leadSix], [$leadSeven]);
        $this->assertQueries([
            "SELECT COUNT(l.id) as count FROM {$prefix}leads l WHERE (l.date_identified IS NOT NULL) AND (EXISTS(SELECT 1 FROM {$prefix}lead_lists_leads llu WHERE (l.id = llu.lead_id) AND (llu.manually_removed = 0)))",
            "SELECT l.* FROM {$prefix}leads l WHERE (l.date_identified IS NOT NULL) AND (EXISTS(SELECT 1 FROM {$prefix}lead_lists_leads llu WHERE (l.id = llu.lead_id) AND (llu.manually_removed = 0))) ORDER BY l.last_active DESC, l.id DESC LIMIT 30",
        ], $previousQueries);
    }

    public function testSegmentSearchWithBooleanOperators(): void
    {
        $one   = $this->createLead('one');
        $two   = $this->createLead('two');
        $three = $this->createLead('three');
        $four  = $this->createLead('four');
        $first = $this->createLeadList('boolean-first', [], $one, $two);
        $last  = $this->createLeadList('boolean-last', [], $two, $three);
        $this->em->flush();
        $this->em->clear();

        $this->assertSearchResult(urlencode('segment:'.$first->getAlias().' OR email:'.$four->getEmail()), [$one, $two, $four], [$three]);
        $this->assertSearchResult(urlencode('segment:'.$first->getAlias().' AND segment:'.$last->getAlias()), [$two], [$one, $three, $four]);
        $this->assertSearchResult(urlencode('segment:'.$first->getAlias().' OR segment:'.$last->getAlias()), [$one, $two, $three], [$four]);
        $this->assertSearchResult(urlencode('!segment:'.$first->getAlias().' OR email:'.$one->getEmail()), [$one, $three, $four], [$two]);
        $this->assertSearchResult(urlencode('email:'.$four->getEmail().' OR email:'.$three->getEmail().' AND segment:'.$first->getAlias()), [$four], [$one, $two, $three]);
    }

    public function testSegmentAndSourceInDifferentOrBranchesKeepTheirPredicates(): void
    {
        $outside = $this->createLead('outside');
        $inside  = $this->createLead('inside');
        $list    = $this->createLeadList('branch-list', [], $inside);
        $this->em->flush();
        $this->em->clear();

        $this->assertSearchResult(
            urlencode('email:'.$outside->getEmail().' AND segment:'.$list->getAlias().' OR email:'.$inside->getEmail().' AND segment_source:filter_added'),
            [$inside],
            [$outside]
        );
        $this->assertSearchResult(
            urlencode('email:'.$inside->getEmail().' AND segment_source:filter_added OR email:'.$outside->getEmail().' AND segment:'.$list->getAlias()),
            [$inside],
            [$outside]
        );
    }

    public function testSegmentSourceFusionStaysWithinEachOrBranch(): void
    {
        $one = $this->createLead('one');
        $removed = $this->createLead('removed');
        $three = $this->createLead('three');
        $outside = $this->createLead('outside');
        $first = $this->createLeadList('removed-branch', [], $one);
        $second = $this->createLeadList('active-branch', [], $three);
        $membership = new ListLead();
        $membership->setLead($removed);
        $membership->setList($first);
        $membership->setDateAdded(new \DateTime());
        $membership->setManuallyAdded(false);
        $membership->setManuallyRemoved(true);
        $this->em->persist($membership);
        $this->em->flush();
        $this->em->clear();

        $removedBranch = 'segment:'.$first->getAlias().' segment_source:manually_removed';
        $outsideBranch = 'email:'.$outside->getEmail();
        $activeBranch = 'segment:'.$second->getAlias().' segment_source:filter_added';
        $this->assertSearchResult(urlencode($removedBranch.' OR '.$outsideBranch), [$removed, $outside], [$one, $three]);
        $this->assertSearchResult(urlencode($outsideBranch.' OR '.$removedBranch), [$removed, $outside], [$one, $three]);
        $this->assertSearchResult(urlencode($removedBranch.' OR '.$activeBranch), [$removed, $three], [$one, $outside]);
        $this->assertSearchResult(urlencode('('.$removedBranch.') OR ('.$activeBranch.')'), [$removed, $three], [$one, $outside]);
        $this->assertSearchResult(urlencode('segment:'.$first->getAlias().' (segment_source:manually_removed) OR '.$outsideBranch), [$removed, $outside], [$one, $three]);
    }

    public function testNegatedGroupsPreserveTheirBooleanMeaning(): void
    {
        $one = $this->createLead('one');
        $two = $this->createLead('two');
        $three = $this->createLead('three');
        $list = $this->createLeadList('negated-group', [], $one);
        $membership = new ListLead();
        $membership->setLead($two);
        $membership->setList($list);
        $membership->setDateAdded(new \DateTime());
        $membership->setManuallyAdded(false);
        $membership->setManuallyRemoved(true);
        $this->em->persist($membership);
        $this->em->flush();
        $this->em->clear();

        $this->assertSearchResult(urlencode('!email:'.$one->getEmail()), [$two, $three], [$one]);
        $this->assertSearchResult(urlencode('!(email:'.$one->getEmail().')'), [$two, $three], [$one]);
        $this->assertSearchResult(urlencode('!(email:'.$one->getEmail().' OR email:'.$two->getEmail().')'), [$three], [$one, $two]);
        $this->assertSearchResult(urlencode('!(!email:'.$one->getEmail().')'), [$one], [$two, $three]);
        $this->assertSearchResult(urlencode('!(segment:'.$list->getAlias().' segment_source:manually_removed)'), [$one, $three], [$two]);
        $this->assertSearchResult(urlencode('!(segment:'.$list->getAlias().' OR segment_source:manually_removed)'), [$three], [$one, $two]);
        $this->assertSearchResult(urlencode('!(segment:('.$list->getAlias().' OR missing) OR segment_source:manually_removed)'), [$three], [$one, $two]);
        // A segment inside NOT is not a positive context for an outer source.
        $this->assertSearchResult(urlencode('!(segment:'.$list->getAlias().') segment_source:manually_removed'), [], [$one, $two, $three]);
    }

    public function testQuotedSegmentAliasAtGroupEndKeepsBothOrBranches(): void
    {
        $one = $this->createLead('quote-first');
        $two = $this->createLead('quote-second');
        $outside = $this->createLead('quote-outside');
        $first = $this->createLeadList('quote-first-list', [], $one);
        $second = $this->createLeadList('quote-second-list', [], $two);
        $this->em->flush();
        $this->em->clear();
        $group = 'segment:('.$first->getAlias().' OR "'.$second->getAlias().'"';
        foreach ([$group.')', $group.' )', $group.') '] as $query) {
            $this->assertSearchResult(urlencode($query), [$one, $two], [$outside]);
        }
        foreach (['segment:""', 'segment:("")', 'segment:" "', 'segment:!()', 'segment:!( )', 'segment:!(   )', 'segment:!(( ))', 'segment:!(())', 'segment:!((( )))', '!(segment:!( ))', 'segment:('.$first->getAlias().' AND +)', 'segment:('.$first->getAlias().' AND !)'] as $query) {
            $this->assertSearchResult(urlencode($query), [], [$one, $two, $outside]);
        }
        $this->assertSearchResult(urlencode('segment:("" OR '.$first->getAlias().')'), [$one], [$two, $outside]);
        $this->assertSearchResult(urlencode('segment:!(( ) OR '.$first->getAlias().')'), [$two, $outside], [$one]);
    }

    public function testSegmentSearchWithSeveralMatchingSegmentIds(): void
    {
        $one   = $this->createLead('one');
        $two   = $this->createLead('two');
        $three = $this->createLead('three');
        $this->createLeadList('shared-alias', [], $one, $two);
        $this->createLeadList('shared-alias', [], $two);
        $this->em->flush();
        $this->em->clear();

        // The membership predicate must not multiply contacts that belong to both matching segments.
        $this->assertSearchResult(urlencode('segment:shared-alias OR email:'.$three->getEmail()), [$one, $two, $three], []);
        $this->assertSearchResult(urlencode('segment:shared-alias'), [$one, $two], [$three]);
    }

    public function testUnsegmentedIgnoresManuallyRemovedMemberships(): void
    {
        $activeLead     = $this->createLead('kilo');
        $removedLead    = $this->createLead('lima');
        $unassignedLead = $this->createLead('mike');

        $list = $this->createLeadList('removed-list', [], $activeLead);

        $manuallyRemovedListLead = new ListLead();
        $manuallyRemovedListLead->setLead($removedLead);
        $manuallyRemovedListLead->setList($list);
        $manuallyRemovedListLead->setDateAdded(new \DateTime());
        $manuallyRemovedListLead->setManuallyAdded(false);
        $manuallyRemovedListLead->setManuallyRemoved(true);
        $this->em->persist($manuallyRemovedListLead);

        $this->em->flush();
        $this->em->clear();
        $this->client->enableProfiler();

        $this->assertSearchResult('is%3Aunsegmented', [$removedLead, $unassignedLead], [$activeLead]);
        $this->assertSearchResult('!is%3Aunsegmented', [$activeLead], [$removedLead, $unassignedLead]);
    }

    public function testSegmentSourceSearch(): void
    {
        $leadOne   = $this->createLead('one');
        $leadTwo   = $this->createLead('two');
        $leadThree = $this->createLead('three');

        $list = $this->createLeadList('first-list', [$leadTwo], $leadOne, $leadTwo, $leadThree);

        $this->em->flush();
        $this->em->clear();

        $leadRepository = $this->em->getRepository(Lead::class);
        $this->assertInstanceOf(LeadRepository::class, $leadRepository);
        $this->assertContains('mautic.lead.lead.searchcommand.source', $leadRepository->getSearchCommands());
        $this->client->enableProfiler();

        $this->assertSearchResult('segment%3A'.$list->getAlias().'%20segment_source%3Amanually_added', [$leadTwo], [$leadOne, $leadThree]);
        $this->assertSearchResult('segment%3A'.$list->getAlias().'%20segment_source%3Afilter_added', [$leadOne, $leadThree], [$leadTwo]);
        $this->assertSearchResult('segment_source%3Amanually_added%20segment%3A'.$list->getAlias(), [$leadTwo], [$leadOne, $leadThree]);
        $this->assertSearchResult('segment_source%3Afilter_added%20segment%3A'.$list->getAlias(), [$leadOne, $leadThree], [$leadTwo]);
        $this->assertSearchUsesSingleSegmentMembershipLookup();
        $this->assertSearchResult('segment%3A'.$list->getAlias().'%20!segment_source%3Amanually_added', [$leadOne, $leadThree], [$leadTwo]);
        $this->assertSearchResult('!segment_source%3Amanually_added%20segment%3A'.$list->getAlias(), [$leadOne, $leadThree], [$leadTwo]);
        $this->assertSearchResult('segment_source%3Amanually_added', [], [$leadOne, $leadTwo, $leadThree]);
        $this->assertSearchResult('!segment%3A'.$list->getAlias().'%20segment_source%3Amanually_added', [], [$leadOne, $leadTwo, $leadThree]);
        $this->assertSearchResult('segment_source%3Amanually_added%20!segment%3A'.$list->getAlias(), [], [$leadOne, $leadTwo, $leadThree]);
    }

    public function testSegmentSourceSearchManuallyRemoved(): void
    {
        $leadOne   = $this->createLead('one');
        $leadTwo   = $this->createLead('two');
        $leadThree = $this->createLead('three');

        $list = $this->createLeadList('removed-list', [], $leadOne, $leadTwo);

        // Removing a filter-added contact stores manually_added=false with manually_removed=true.
        $listLead = new ListLead();
        $listLead->setLead($leadThree);
        $listLead->setList($list);
        $listLead->setDateAdded(new \DateTime());
        $listLead->setManuallyAdded(false);
        $listLead->setManuallyRemoved(true);
        $this->em->persist($listLead);

        $this->em->flush();
        $this->em->clear();

        $this->assertSearchResult('segment%3A'.$list->getAlias().'%20segment_source%3Amanually_removed', [$leadThree], [$leadOne, $leadTwo]);
        $this->assertSearchResult('segment_source%3Amanually_removed%20segment%3A'.$list->getAlias(), [$leadThree], [$leadOne, $leadTwo]);
        $this->assertSearchResult('segment%3A'.$list->getAlias().'%20segment_source%3Afilter_added', [$leadOne, $leadTwo], [$leadThree]);
        $this->assertSearchResult('segment%3A'.$list->getAlias().'%20!segment_source%3Amanually_removed', [$leadOne, $leadTwo], [$leadThree]);
    }

    public function testSegmentSourceSearchManuallyRemovedKeepsUnrelatedOrGroup(): void
    {
        $leadOne   = $this->createLead('one');
        $leadTwo   = $this->createLead('two');
        $leadThree = $this->createLead('three');
        $leadFour  = $this->createLead('four');

        $list = $this->createLeadList('removed-or-list', [], $leadOne, $leadTwo);

        $listLead = new ListLead();
        $listLead->setLead($leadThree);
        $listLead->setList($list);
        $listLead->setDateAdded(new \DateTime());
        $listLead->setManuallyAdded(true);
        $listLead->setManuallyRemoved(true);
        $this->em->persist($listLead);

        // Second removed contact in the same segment, with an email that matches neither filter.
        $listLeadFour = new ListLead();
        $listLeadFour->setLead($leadFour);
        $listLeadFour->setList($list);
        $listLeadFour->setDateAdded(new \DateTime());
        $listLeadFour->setManuallyAdded(false);
        $listLeadFour->setManuallyRemoved(true);
        $this->em->persist($listLeadFour);

        $this->em->flush();
        $this->em->clear();

        $orGroup = '%28email%3Athree%40mail.tld%20OR%20email%3Aone%40mail.tld%29';
        $this->assertSearchResult('segment%3A'.$list->getAlias().'%20segment_source%3Amanually_removed%20email%3Athree%40mail.tld', [$leadThree], [$leadOne, $leadTwo, $leadFour]);
        $this->assertSearchResult('segment%3A'.$list->getAlias().'%20segment_source%3Amanually_removed%20'.$orGroup, [$leadThree], [$leadOne, $leadTwo, $leadFour]);
    }

    /**
     * @param string[] $expectedQueries
     * @param string[] $previousQueries
     */
    private function assertQueries(array $expectedQueries, array &$previousQueries): void
    {
        /** @var DoctrineDataCollector $dbCollector */
        $dbCollector       = $this->client->getProfile()->getCollector('db');
        $allQueries        = $dbCollector->getQueries()['default'];
        $queries           = array_diff_key($allQueries, $previousQueries);
        $previousQueries   = $allQueries;
        $doctrineExtension = new DoctrineExtension();

        $queries = array_map(fn (array $query) => $doctrineExtension->replaceQueryParameters($query['sql'], $query['params']), $queries);

        foreach ($expectedQueries as $expectedQuery) {
            $matchedQueries = array_filter($queries, fn (string $query): bool => $expectedQuery === $query);
            $this->assertCount(1, $matchedQueries, sprintf('The query "%s" was expected to be executed once.', $expectedQuery));
        }
    }

    /**
     * @param Lead[] $expectedLeads
     * @param Lead[] $notExpectedLeads
     */
    private function assertSearchResult(string $search, array $expectedLeads, array $notExpectedLeads): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts?search='.$search);
        self::assertResponseIsSuccessful();
        $responseText = $crawler->text();

        foreach ($expectedLeads as $expectedLead) {
            $this->assertStringContainsString($expectedLead->getEmail(), $responseText, sprintf('Lead with the email "%s" should be in the result.', $expectedLead->getEmail()));
        }

        foreach ($notExpectedLeads as $notExpectedLead) {
            $this->assertStringNotContainsString($notExpectedLead->getEmail(), $responseText, sprintf('Lead with the email "%s" should not be in the result.', $notExpectedLead->getEmail()));
        }
    }

    private function assertSearchUsesSingleSegmentMembershipLookup(): void
    {
        /** @var DoctrineDataCollector $dbCollector */
        $dbCollector = $this->client->getProfile()->getCollector('db');
        $queries     = array_filter(
            $dbCollector->getQueries()['default'],
            fn (array $query): bool => str_contains($query['sql'], 'FROM '.MAUTIC_TABLE_PREFIX.'lead_lists_leads')
        );

        $this->assertNotEmpty($queries);
        foreach ($queries as $query) {
            $this->assertSame(1, substr_count($query['sql'], 'FROM '.MAUTIC_TABLE_PREFIX.'lead_lists_leads'), $query['sql']);
        }
    }

    /**
     * @throws ORMException
     */
    private function createLead(string $lastName): Lead
    {
        $lead = new Lead();
        $lead->setLastname($lastName);
        $lead->setEmail(sprintf('%s@mail.tld', $lastName));
        $this->em->persist($lead);

        return $lead;
    }

    /**
     * @param Lead[] $manuallyAddedLeads
     *
     * @throws ORMException
     */
    private function createLeadList(string $name, array $manuallyAddedLeads, Lead ...$leads): LeadList
    {
        $leadList = new LeadList();
        $leadList->setName($name);
        $leadList->setPublicName($name);
        $leadList->setAlias(mb_strtolower($name));
        $this->em->persist($leadList);

        foreach ($leads as $lead) {
            $this->addLeadToList($lead, $leadList, in_array($lead, $manuallyAddedLeads, true));
        }

        return $leadList;
    }

    private function addLeadToList(Lead $lead, LeadList $sourceList, bool $manuallyAdded): void
    {
        $listLead = new ListLead();
        $listLead->setLead($lead);
        $listLead->setList($sourceList);
        $listLead->setDateAdded(new \DateTime());
        $listLead->setManuallyAdded($manuallyAdded);
        $this->em->persist($listLead);
    }
}
