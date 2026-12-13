<?php

declare(strict_types=1);

namespace Mautic\PageBundle\Tests\Validator;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\PageBundle\Entity\Hit;
use Mautic\PageBundle\Entity\Page;
use Mautic\PageBundle\Validator\PageHitValidator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Context\ExecutionContext;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Violation\ConstraintViolationBuilder;

#[AllowMockObjectsWithoutExpectations]
final class PageHitValidatorTest extends TestCase
{
    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\CoreBundle\Helper\CoreParametersHelper
     */
    private MockObject $coreParametersHelperMock;

    private Stub&Constraint $constraintMock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->coreParametersHelperMock = $this->createMock(CoreParametersHelper::class);
        $this->constraintMock           = $this->createStub(Constraint::class);
    }

    public function testWhenPageHitValidatorIsDisabled(): void
    {
        $this->coreParametersHelperMock->expects($this->once())
            ->method('get')
            ->with('validate_page_hit_required_data')
            ->willReturn(false);

        $pageHitValidator = new PageHitValidator($this->coreParametersHelperMock);

        $pageHitValidator->validate(null, $this->constraintMock);
    }

    public function testWhenHitObjectIsNull(): void
    {
        $this->coreParametersHelperMock->expects($this->once())
            ->method('get')
            ->with('validate_page_hit_required_data')
            ->willReturn(true);

        $pageHitValidator = new PageHitValidator($this->coreParametersHelperMock);

        $this->expectException(UnexpectedTypeException::class);
        $pageHitValidator->validate(null, $this->constraintMock);
    }

    public function testWhenStatusCodeIs404(): void
    {
        $hitMock = new Hit();
        $hitMock->setCode(404);

        $this->coreParametersHelperMock->expects($this->once())
            ->method('get')
            ->with('validate_page_hit_required_data')
            ->willReturn(true);

        $pageHitValidator = new PageHitValidator($this->coreParametersHelperMock);

        $pageHitValidator->validate($hitMock, $this->constraintMock);
    }

    public function testWhenPageIsNotNull(): void
    {
        $pageMock = new Page();
        $pageMock->setTitle('TestPage');

        $hitMock = new Hit();
        $hitMock->setCode(200);
        $hitMock->setPage($pageMock);

        $this->coreParametersHelperMock->expects($this->once())
            ->method('get')
            ->with('validate_page_hit_required_data')
            ->willReturn(true);

        $pageHitValidator = new PageHitValidator($this->coreParametersHelperMock);

        $pageHitValidator->validate($hitMock, $this->constraintMock);
    }

    public function testWhenRequiredDataIsNull(): void
    {
        $hitMock = new Hit();
        $hitMock->setCode(200);

        $this->coreParametersHelperMock->expects($this->once())
            ->method('get')
            ->with('validate_page_hit_required_data')
            ->willReturn(true);

        // mock the violation builder
        $builder = $this->getMockBuilder(ConstraintViolationBuilder::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['addViolation'])
            ->getMock();

        // mock the validator context
        $context = $this->getMockBuilder(ExecutionContext::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['buildViolation'])
            ->getMock();

        $builder->expects($this->once())
            ->method('addViolation');

        $context->expects($this->once())
            ->method('buildViolation')
            ->with('page_id / redirect_id / page_url & page_title should not be empty')
            ->willReturn($builder);

        $pageHitValidator = new PageHitValidator($this->coreParametersHelperMock);

        $pageHitValidator->validateInContext($hitMock, $this->constraintMock, $context);
    }
}
