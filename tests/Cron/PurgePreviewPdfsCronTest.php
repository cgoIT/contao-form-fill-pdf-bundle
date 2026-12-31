<?php

declare(strict_types=1);

/*
 * This file is part of cgoit\contao-form-fill-pdf-bundle for Contao Open Source CMS.
 *
 * @copyright  Copyright (c) 2026, cgoIT
 * @author     cgoIT <https://cgo-it.de>
 * @license    LGPL-3.0-or-later
 */

namespace Cgoit\FormFillPdfBundle\Tests\Cron;

use Cgoit\FormFillPdfBundle\Cron\PurgePreviewPdfsCron;
use Cgoit\FormFillPdfBundle\Tests\ContaoTestCase;
use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\StringUtil;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\Filesystem\Filesystem;

final class PurgePreviewPdfsCronTest extends ContaoTestCase
{
    private const string FOLDER_UUID = '22222222-2222-2222-2222-222222222222';

    private string $projectDir;

    private Connection $db;

    private Filesystem $fs;

    /**
     * @var list<string> the paths removed from the file manager
     */
    private array $deleted = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->fs = new Filesystem();
        $this->deleted = [];
        $this->projectDir = sys_get_temp_dir().'/fp-cron-'.bin2hex(random_bytes(6));
        $this->fs->mkdir($this->projectDir.'/files/out/preview');

        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('CREATE TABLE tl_form (id INTEGER PRIMARY KEY, fpFill TEXT, fpConfigs BLOB)');

        $this->container->setParameter('kernel.project_dir', $this->projectDir);
        $this->container->setParameter('kernel.charset', 'UTF-8');

        $this->createFileModel(self::FOLDER_UUID, 'files/out');
    }

    protected function tearDown(): void
    {
        $this->fs->remove($this->projectDir);

        parent::tearDown();
    }

    public function testDeletesOnlyExpiredPreviews(): void
    {
        $this->addForm(['fpPreviewRetention' => '2']);

        $expired = $this->addFile('files/out/preview/old.pdf', 3);
        $fresh = $this->addFile('files/out/preview/new.pdf', 1);
        $other = $this->addFile('files/out/preview/readme.txt', 3);
        $final = $this->addFile('files/out/final.pdf', 3);

        $this->purge();

        $this->assertFileDoesNotExist($expired);
        $this->assertFileExists($fresh);
        $this->assertFileExists($other);
        $this->assertFileExists($final);
        $this->assertSame(['files/out/preview/old.pdf'], $this->deleted);
    }

    public function testKeepsEverythingWithoutRetention(): void
    {
        $this->addForm(['fpPreviewRetention' => '']);

        $file = $this->addFile('files/out/preview/old.pdf', 1000);

        $this->purge();

        $this->assertFileExists($file);
    }

    public function testTheLongestRetentionOfASharedFolderWins(): void
    {
        $this->addForm(['fpPreviewRetention' => '1']);
        $this->addForm(['fpPreviewRetention' => '48']);

        $file = $this->addFile('files/out/preview/old.pdf', 3);

        $this->purge();

        $this->assertFileExists($file);
    }

    /**
     * @param array<string, string> $config
     */
    private function addForm(array $config): void
    {
        $config['fpTargetFolder'] = StringUtil::uuidToBin(self::FOLDER_UUID);

        $this->db->insert('tl_form', ['fpFill' => '1', 'fpConfigs' => serialize([$config])]);
    }

    private function addFile(string $path, int $ageInHours): string
    {
        $this->fs->touch($this->projectDir.'/'.$path, time() - $ageInHours * 3600);

        return $this->projectDir.'/'.$path;
    }

    private function purge(): void
    {
        $dbafs = $this->createStub(Adapter::class);
        $dbafs
            ->method('__call')
            ->willReturnCallback(
                function (string $method, array $arguments): void {
                    $this->assertSame('deleteResource', $method);

                    $this->deleted[] = $arguments[0];
                },
            )
        ;

        $framework = $this->createStub(ContaoFramework::class);
        $framework
            ->method('getAdapter')
            ->willReturn($dbafs)
        ;

        (new PurgePreviewPdfsCron($this->projectDir, $this->db, $framework))();
    }
}
