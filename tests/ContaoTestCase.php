<?php

declare(strict_types=1);

/*
 * This file is part of cgoit\contao-form-fill-pdf-bundle for Contao Open Source CMS.
 *
 * @copyright  Copyright (c) 2026, cgoIT
 * @author     cgoIT <https://cgo-it.de>
 * @license    LGPL-3.0-or-later
 */

namespace Cgoit\FormFillPdfBundle\Tests;

use Contao\DcaExtractor;
use Contao\FilesModel;
use Contao\FormFieldModel;
use Contao\FormModel;
use Contao\Model;
use Contao\Model\Registry;
use Contao\StringUtil;
use Contao\System;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Minimal Contao environment without kernel and database: models come from the model registry.
 */
abstract class ContaoTestCase extends TestCase
{
    private const array MODELS = ['tl_form' => FormModel::class, 'tl_files' => FilesModel::class, 'tl_form_field' => FormFieldModel::class];

    protected ContainerBuilder $container;

    protected function setUp(): void
    {
        $this->container = new ContainerBuilder();
        $this->container->setParameter('kernel.cache_dir', sys_get_temp_dir().'/cgoit-form-fill-pdf-tests');
        $this->container->setParameter('kernel.debug', false);

        System::setContainer($this->container);

        $extractors = [];

        foreach (self::MODELS as $table => $class) {
            $GLOBALS['TL_MODELS'][$table] = $class;

            // Prevent the DCA extractor from loading the DCA files
            $extractors[$table] = (new \ReflectionClass(DcaExtractor::class))->newInstanceWithoutConstructor();
        }

        (new \ReflectionProperty(DcaExtractor::class, 'arrUniqueFields'))->setValue($extractors['tl_files'], ['path']);
        (new \ReflectionProperty(DcaExtractor::class, 'arrInstances'))->setValue(null, $extractors);
        $this->setColumnCastTypes(array_fill_keys(array_keys(self::MODELS), []));
        Registry::getInstance()->reset();
    }

    protected function tearDown(): void
    {
        Registry::getInstance()->reset();
        System::setContainer(new ContainerBuilder());
        (new \ReflectionProperty(DcaExtractor::class, 'arrInstances'))->setValue(null, []);
        $this->setColumnCastTypes([]);
        unset($GLOBALS['TL_MODELS'], $GLOBALS['TL_DCA'], $GLOBALS['TL_ADMIN_EMAIL']);
    }

    /**
     * Contao 5 caches the column types, Contao 6 has no such cache anymore.
     *
     * @param array<string, array<mixed>> $types
     */
    private function setColumnCastTypes(array $types): void
    {
        if (property_exists(Model::class, 'arrColumnCastTypes')) {
            (new \ReflectionProperty(Model::class, 'arrColumnCastTypes'))->setValue(null, $types);
        }
    }

    /**
     * @template T of Model
     *
     * @param class-string<T>      $class
     * @param array<string, mixed> $row
     *
     * @return T
     */
    protected function createModel(string $class, array $row): Model
    {
        // Model::setRow() would require services from the container
        $model = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Model::class, 'arrData'))->setValue($model, $row);
        Registry::getInstance()->register($model);

        return $model;
    }

    protected function createFileModel(string $uuid, string $path, string $hash = ''): FilesModel
    {
        $uuid = StringUtil::uuidToBin($uuid);
        $model = $this->createModel(FilesModel::class, ['id' => crc32($path), 'uuid' => $uuid, 'path' => $path, 'type' => 'file', 'hash' => $hash]);

        Registry::getInstance()->registerAlias($model, 'uuid', $uuid);

        return $model;
    }
}
