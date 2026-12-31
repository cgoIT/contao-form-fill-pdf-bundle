<?php

declare(strict_types=1);

/*
 * This file is part of cgoit\contao-form-fill-pdf-bundle for Contao Open Source CMS.
 *
 * @copyright  Copyright (c) 2026, cgoIT
 * @author     cgoIT <https://cgo-it.de>
 * @license    LGPL-3.0-or-later
 */

namespace Cgoit\FormFillPdfBundle\Cron;

use Contao\CoreBundle\DependencyInjection\Attribute\AsCronJob;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Dbafs;
use Contao\FilesModel;
use Contao\StringUtil;
use Doctrine\DBAL\Connection;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Deletes the preview PDFs of multi page forms, which were never submitted or are outdated.
 */
#[AsCronJob('hourly')]
class PurgePreviewPdfsCron
{
    public function __construct(
        private readonly string $projectDir,
        private readonly Connection $db,
        private readonly ContaoFramework $framework,
    ) {
    }

    /**
     * @param array<mixed> $config
     */
    public static function getPreviewFolderName(array $config): string
    {
        // No path separators and no dot folders
        return trim(StringUtil::sanitizeFileName((string) ($config['fpPreviewFolder'] ?? '')), '. ') ?: 'preview';
    }

    public function __invoke(): void
    {
        $this->framework->initialize();

        $fs = new Filesystem();
        $dbafs = $this->framework->getAdapter(Dbafs::class);

        foreach ($this->getPreviewFolders() as $folder => $hours) {
            foreach (glob($this->projectDir.'/'.$folder.'/*.pdf') ?: [] as $file) {
                if (filemtime($file) >= time() - $hours * 3600) {
                    continue;
                }

                $fs->remove($file);
                $dbafs->deleteResource($folder.'/'.basename($file));
            }
        }
    }

    /**
     * @return array<string, int> the retention in hours per folder
     */
    private function getPreviewFolders(): array
    {
        $folders = [];

        foreach ($this->db->fetchFirstColumn("SELECT fpConfigs FROM tl_form WHERE fpFill='1'") as $fpConfigs) {
            foreach (StringUtil::deserialize($fpConfigs, true) as $config) {
                $hours = (int) ($config['fpPreviewRetention'] ?? 0);

                if ($hours < 1 || null === $target = FilesModel::findByUuid($config['fpTargetFolder'])) {
                    continue;
                }

                $folder = $target->path.'/'.self::getPreviewFolderName($config);

                // If configurations share a folder, no file is deleted too early
                $folders[$folder] = max($hours, $folders[$folder] ?? 0);
            }
        }

        return $folders;
    }
}
