<?php

declare(strict_types=1);

namespace Cgoit\FormFillPdfBundle\Tests\EventListener\DataContainer;

use Cgoit\FormFillPdfBundle\EventListener\DataContainer\FormFieldFpConfigsOptionsListener;
use Cgoit\FormFillPdfBundle\Tests\ContaoTestCase;
use Contao\DataContainer;
use Contao\FormModel;

class FormFieldFpConfigsOptionsListenerTest extends ContaoTestCase
{
    public function testReturnsTheConfigNamesOfTheForm(): void
    {
        $this->createModel(FormModel::class, ['id' => 3, 'fpConfigs' => serialize([['fpName' => 'contract'], ['fpName' => 'other']])]);

        $dc = $this->createStub(DataContainer::class);
        $dc->method('__get')->willReturn((object) ['pid' => 3]);

        $this->assertSame(['contract' => 'contract', 'other' => 'other'], (new FormFieldFpConfigsOptionsListener())($dc));
    }

    public function testReturnsNothingWithoutDataContainer(): void
    {
        $this->assertSame([], (new FormFieldFpConfigsOptionsListener())(null));
    }
}
