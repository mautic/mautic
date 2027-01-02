<?php

declare(strict_types=1);

namespace Mautic\InstallBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\LeadField;

final class LeadFieldLabelsTest extends MauticMysqlTestCase
{
    public function testInstalledFieldsHaveTranslatedLabels(): void
    {
        $labels = [];
        foreach ($this->em->getRepository(LeadField::class)->findAll() as $field) {
            $labels[$field->getAlias()] = $field->getLabel();
        }

        $untranslated = array_filter($labels, static fn (string $label): bool => str_starts_with($label, 'mautic.'));

        $this->assertSame([], $untranslated);
        $this->assertSame('LinkedIn', $labels['linkedin'] ?? null);
    }
}
