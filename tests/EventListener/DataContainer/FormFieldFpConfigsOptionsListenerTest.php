<?php

declare(strict_types=1);

/*
 * This file is part of cgoit\contao-form-fill-pdf-bundle for Contao Open Source CMS.
 *
 * @copyright  Copyright (c) 2026, cgoIT
 * @author     cgoIT <https://cgo-it.de>
 * @license    LGPL-3.0-or-later
 */

namespace Cgoit\FormFillPdfBundle\Tests\EventListener\DataContainer;

use Cgoit\FormFillPdfBundle\EventListener\DataContainer\FormFieldFpConfigsOptionsListener;
use Cgoit\FormFillPdfBundle\Tests\ContaoTestCase;
use Contao\DataContainer;
use Contao\FormModel;

final class FormFieldFpConfigsOptionsListenerTest extends ContaoTestCase
{
    public function testReturnsTheConfigNamesOfTheForm(): void
    {
        $this->createModel(FormModel::class, ['id' => 3, 'fpConfigs' => serialize([['fpName' => 'contract'], ['fpName' => 'other']])]);

        $dc = $this->createStub(DataContainer::class);
        $dc
            ->method('__get')
            ->willReturn((object) ['pid' => 3])
        ;

        $this->assertSame(['contract' => 'contract', 'other' => 'other'], (new FormFieldFpConfigsOptionsListener())($dc));
    }

    public function testReturnsNothingWithoutDataContainer(): void
    {
        $this->assertSame([], (new FormFieldFpConfigsOptionsListener())(null));
    }
}
