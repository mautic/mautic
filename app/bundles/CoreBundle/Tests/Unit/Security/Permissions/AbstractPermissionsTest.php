<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Security\Permissions;

use Mautic\CoreBundle\Security\Permissions\AbstractPermissions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormBuilderInterface;

final class AbstractPermissionsTest extends TestCase
{
    public function testFullIsLastExtendedPermission(): void
    {
        $permissions = new class extends AbstractPermissions {
            public function getName(): string
            {
                return 'test';
            }

            public function expose(): void
            {
                $this->addExtendedPermissions('things');
            }

            public function exposeForm(FormBuilderInterface $builder): void
            {
                $this->addExtendedFormFields('test', 'things', $builder, [], true);
            }
        };

        $permissions->expose();
        $levels = array_keys($permissions->getPermissions()['things']);
        $this->assertSame('full', end($levels));

        $builder = $this->createMock(FormBuilderInterface::class);
        $builder->expects($this->once())->method('add')->with(
            'test:things',
            $this->anything(),
            $this->callback(static function (array $options): bool {
                $choices = array_values($options['choices']);

                return 'full' === end($choices) && in_array('publishother', $choices, true);
            })
        );
        $permissions->exposeForm($builder);
    }
}
