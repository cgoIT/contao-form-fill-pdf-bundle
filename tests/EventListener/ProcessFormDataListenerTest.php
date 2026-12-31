<?php

declare(strict_types=1);

/*
 * This file is part of cgoit\contao-form-fill-pdf-bundle for Contao Open Source CMS.
 *
 * @copyright  Copyright (c) 2026, cgoIT
 * @author     cgoIT <https://cgo-it.de>
 * @license    LGPL-3.0-or-later
 */

namespace Cgoit\FormFillPdfBundle\Tests\EventListener;

use Cgoit\FormFillPdfBundle\EventListener\ProcessFormDataListener;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProcessFormDataListenerTest extends TestCase
{
    private const array SUBMITTED = ['name' => 'Jane'];

    private Connection $db;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('CREATE TABLE tl_lead (id INTEGER PRIMARY KEY, post_data TEXT)');
        $this->db->executeStatement('CREATE TABLE tl_lead_data (id INTEGER PRIMARY KEY, pid INTEGER, tstamp INTEGER, name TEXT, value TEXT, label TEXT)');
        $this->db->insert('tl_lead', ['id' => 7, 'post_data' => serialize(self::SUBMITTED)]);
    }

    public function testStoresThePdfsMarkedForLeads(): void
    {
        $files = [
            'contract' => ['uuid' => 'abc', 'name' => 'a.pdf', 'full_path' => '/p/a.pdf'],
            'other' => ['uuid' => 'def', 'name' => 'b.pdf', 'full_path' => '/p/b.pdf'],
        ];

        (new ProcessFormDataListener($this->db))(self::SUBMITTED, $this->formConfig('1'), $files);

        $rows = $this->db->fetchAllAssociative('SELECT pid, name, value, label FROM tl_lead_data');
        $this->assertSame([['pid' => 7, 'name' => 'contract', 'value' => 'abc', 'label' => '/p/a.pdf']], $rows);
    }

    /**
     * @param array<mixed> $submitted
     */
    #[DataProvider('nothingToStoreProvider')]
    public function testStoresNothing(string $fpFill, array $submitted, string $fileName): void
    {
        $files = [$fileName => ['name' => 'a.pdf', 'full_path' => '/p/a.pdf']];

        (new ProcessFormDataListener($this->db))($submitted, $this->formConfig($fpFill), $files);

        $this->assertSame([], $this->db->fetchAllAssociative('SELECT * FROM tl_lead_data'));
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function nothingToStoreProvider(): iterable
    {
        yield 'filling disabled' => ['', self::SUBMITTED, 'contract'];
        yield 'no matching lead' => ['1', ['name' => 'John'], 'contract'];
        yield 'pdf was not generated' => ['1', self::SUBMITTED, 'upload'];
    }

    /**
     * @return array<string, mixed>
     */
    private function formConfig(string $fpFill): array
    {
        return [
            'fpFill' => $fpFill,
            'fpConfigs' => serialize([['fpName' => 'contract', 'fpLeadStore' => '1'], ['fpName' => 'other', 'fpLeadStore' => '']]),
        ];
    }
}
