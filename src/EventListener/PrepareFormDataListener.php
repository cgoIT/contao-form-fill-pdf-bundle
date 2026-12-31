<?php

declare(strict_types=1);

/*
 * This file is part of cgoit\contao-form-fill-pdf-bundle for Contao Open Source CMS.
 *
 * @copyright  Copyright (c) 2026, cgoIT
 * @author     cgoIT <https://cgo-it.de>
 * @license    LGPL-3.0-or-later
 */

namespace Cgoit\FormFillPdfBundle\EventListener;

use Cgoit\FormFillPdfBundle\Cron\PurgePreviewPdfsCron;
use Cgoit\FormFillPdfBundle\Widget\GeneratePdf;
use Contao\ArrayUtil;
use Contao\CoreBundle\DependencyInjection\Attribute\AsHook;
use Contao\CoreBundle\InsertTag\InsertTagParser;
use Contao\Date;
use Contao\Dbafs;
use Contao\File;
use Contao\FilesModel;
use Contao\Folder;
use Contao\Form;
use Contao\FormFieldModel;
use Contao\StringUtil;
use Contao\System;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use mikehaertl\pdftk\Pdf;
use Symfony\Component\Filesystem\Filesystem;
use Terminal42\LeadsBundle\Terminal42LeadsBundle;
use Terminal42\MultipageFormsBundle\FormManager;
use Terminal42\MultipageFormsBundle\FormManagerFactoryInterface;

#[AsHook('prepareFormData', priority: 100)]
class PrepareFormDataListener
{
    private readonly Filesystem $fs;

    /**
     * @param FormManagerFactoryInterface|null $formManagerFactory
     */
    public function __construct(
        private readonly string $projectDir,
        private readonly Connection $db,
        private readonly InsertTagParser $insertTagParser,
        private $formManagerFactory, // @phpstan-ignore-line
    ) {
        $this->fs = new Filesystem();
    }

    /**
     * @param array<mixed> $submittedData
     * @param array<mixed> $labels
     * @param array<mixed> $arrFields
     * @param array<mixed> $arrFiles
     */
    public function __invoke(array &$submittedData, array $labels, array $arrFields, Form $form, array &$arrFiles): void
    {
        if ($form->fpFill) { // @phpstan-ignore-line
            $formData = $form->getModel()->row();
            $submitted = $submittedData;

            $arrConfiguredConfigs = null;
            $isPreview = false;

            if (null !== $this->formManagerFactory) {
                $manager = $this->formManagerFactory->forFormId((int) $form->id); // @phpstan-ignore-line

                if (
                    $manager->isValidFormFieldCombination()
                    && ((null !== $generatePdfWidget = $this->getGeneratePdfWidget($manager)) || $manager->isLastStep())
                ) {
                    $allData = $manager->getDataOfAllSteps();
                    $isPreview = !$manager->isLastStep();

                    // Replace data by reference and then return so the default Contao routine kicks in
                    $submitted = array_merge($allData->getAllSubmitted(), $submitted);
                    $labels = array_merge($allData->getAllLabels(), $labels);
                    $arrFiles = array_merge($allData->getAllFiles(), $arrFiles);

                    if (null !== $generatePdfWidget) {
                        $arrConfiguredConfigs = StringUtil::deserialize($generatePdfWidget->fpConfigs, true);
                    }
                } else {
                    return;
                }
            }

            $arrConfig = StringUtil::deserialize($formData['fpConfigs'], true);
            $leadStore = false;

            if (null !== $arrConfiguredConfigs) {
                $arrEffectiveConfig = [];

                foreach ($arrConfig as $config) {
                    // On the last step, PDFs with expiring previews are always regenerated
                    if (
                        \in_array($config['fpName'], array_values($arrConfiguredConfigs), true)
                        || (!$isPreview && (int) ($config['fpPreviewRetention'] ?? 0) > 0)
                    ) {
                        $arrEffectiveConfig[] = $config;
                    }
                }
            } else {
                $arrEffectiveConfig = $arrConfig;
            }

            foreach ($arrEffectiveConfig as $config) {
                // Prefix and suffix are configured per PDF, so are the tokens
                $tokens = $this->generateTokens(
                    $this->replaceHiddenInsertTags($submitted, (int) $formData['id'], $config),
                    $formData,
                    $arrFiles,
                    $labels,
                );

                $leadStore |= $this->fillPdf($config, $tokens, $arrFiles, $isPreview);
            }

            if ($leadStore) {
                $submittedData['leads-fp-id'] = md5(uniqid((string) random_int(0, mt_getrandmax()), true));
            }
        }
    }

    /**
     * @param array<mixed> $config
     * @param array<mixed> $tokens
     * @param array<mixed> $files
     */
    private function fillPdf(array $config, array $tokens, array &$files, bool $isPreview): bool
    {
        if (
            !empty($objPdfTemplate = FilesModel::findByUuid($config['fpTemplate']))
            && !empty($objTargetFolder = FilesModel::findByUuid($config['fpTargetFolder']))
        ) {
            $folder = $objTargetFolder->path;

            // Previews with a retention time are separated, so that they can be purged
            if ($isPreview && (int) ($config['fpPreviewRetention'] ?? 0) > 0) {
                $folder .= '/'.PurgePreviewPdfsCron::getPreviewFolderName($config);
                $this->fs->mkdir($this->projectDir.'/'.$folder);
            }

            $fileName = $this->getFileName($tokens, $config, $folder);

            $pdf = new Pdf($objPdfTemplate->getAbsolutePath());
            $result = $pdf
                // Contao encodes the input; decoding here never executes insert tags
                ->fillForm(StringUtil::decodeEntities($tokens))
                ->needAppearances()
            ;

            if (!empty($config['fpFlatten'])) {
                $result = $result->flatten();
            }

            $result = $result->saveAs($this->projectDir.'/'.$folder.'/'.$fileName);

            // Always check for errors
            if (false === $result) {
                System::getContainer()
                    ->get('monolog.logger.contao.general')
                    ->error('[Contao Form Fill PDF] Error during merge: '.$pdf->getError())
                ;
            } else {
                System::getContainer()
                    ->get('monolog.logger.contao.general')
                    ->info('[Contao Form Fill PDF] Merged PDF stored at '.$folder.'/'.$fileName)
                ;

                // PDF is merged. Add it to the array in Session
                $objFile = new File($folder.'/'.$fileName);
                $fileModel = Dbafs::addResource($objFile->path);

                $filledPdf = [
                    'name' => $fileName,
                    'uuid' => StringUtil::binToUuid($fileModel->uuid),
                    'full_path' => $this->projectDir.'/'.$objFile->path,
                    'type' => $objFile->mime,
                    'tmp_name' => $this->projectDir.'/'.$objFile->path,
                    'error' => 0,
                    'size' => $objFile->size,
                    'uploaded' => false,
                ];

                $files[$config['fpName']] = $filledPdf;

                // TODO check if needed. Where is the data removed from the session
                //                $_SESSION['FILES'][$config['fpName']][] = $filledPdf;
            }

            return !empty($config['fpLeadStore']);
        }

        return false;
    }

    /**
     * @param array<mixed> $tokens
     * @param array<mixed> $formData
     */
    private function getFileName(array $tokens, array $formData, string $targetFolder): string
    {
        $strExtension = 'pdf';

        $strTemplate = !empty($formData['fpNameTemplate']) ? StringUtil::decodeEntities($formData['fpNameTemplate']) : $formData['id'].'_'.Date::parse('Y-m-d');

        $strFileName = $this->insertTagParser->replaceInline($strTemplate);
        $strFileName = str_replace(array_keys($tokens), array_values($tokens), $strFileName);
        $strFileName = StringUtil::sanitizeFileName($strFileName);
        $strFileName = str_replace(' ', '_', $strFileName);

        // Do not overwrite existing files
        if (!empty($formData['fpDoNotOverwrite']) && $this->fs->exists($this->projectDir.'/'.$targetFolder.'/'.$strFileName.'.'.$strExtension)) {
            $offset = 1;

            $arrAll = Folder::scan($this->projectDir.'/'.$targetFolder, true);
            $arrFiles = preg_grep('/^'.preg_quote($strFileName, '/').'.*\.'.preg_quote($strExtension, '/').'/', $arrAll);

            foreach ($arrFiles as $strFile) {
                if (preg_match('/__[0-9]+\.'.preg_quote($strExtension, '/').'$/', (string) $strFile)) {
                    $strFile = str_replace('.'.$strExtension, '', (string) $strFile);
                    $intValue = (int) substr($strFile, strrpos($strFile, '_') + 1);

                    $offset = max($offset, $intValue);
                }
            }

            $strFileName = str_replace($strFileName, $strFileName.'__'.++$offset, $strFileName);
        }

        return $strFileName.'.'.$strExtension;
    }

    /**
     * Generate the tokens.
     *
     * @param array<mixed>      $arrData
     * @param array<mixed>      $arrForm
     * @param array<mixed>|null $arrFiles
     * @param array<mixed>      $arrLabels
     *
     * @return array<mixed>
     */
    private function generateTokens(array $arrData, array $arrForm, array|null $arrFiles, array $arrLabels, string $delimiter = ', '): array
    {
        $arrTokens = [];
        $arrTokens['raw_data'] = '';
        $arrTokens['raw_data_filled'] = '';

        foreach ($arrData as $k => $v) {
            $this->flatten($v, 'form_'.$k, $arrTokens, $delimiter);

            $arrTokens['formlabel_'.$k] = $arrLabels[$k] ?? ucfirst((string) $k);
            $arrTokens['raw_data'] .= ($arrLabels[$k] ?? ucfirst((string) $k)).': '.(\is_array($v) ? implode(', ', $v) : $v)."\n";

            if (\is_array($v) || \strlen((string) $v)) {
                $arrTokens['raw_data_filled'] .= ($arrLabels[$k] ?? ucfirst((string) $k)).': '.(\is_array($v) ? implode(', ', $v) : $v)."\n";
            }
        }

        foreach ($arrForm as $k => $v) {
            $this->flatten($v, 'formconfig_'.$k, $arrTokens, $delimiter);
        }

        if (class_exists(Terminal42LeadsBundle::class) && $arrForm['leadEnabled']) {
            $arrLeadData = $this->getLeadData($arrForm, $arrData);

            foreach ($arrLeadData as $k => $v) {
                $this->flatten($v, 'lead_'.$k, $arrTokens, $delimiter);
            }
        }

        // Administrator e-mail
        $arrTokens['admin_email'] = $GLOBALS['TL_ADMIN_EMAIL'];

        // Upload fields
        $arrFileNames = [];

        if (!empty($arrFiles)) {
            foreach ($arrFiles as $fieldName => $file) {
                if ($this->isAssocArray($file)) {
                    if (\array_key_exists('tmp_name', $file)) {
                        $arrTokens['form_'.$fieldName] = $file['tmp_name'];
                        $arrFileNames[] = $file['name'];
                    }
                } else {
                    foreach ($file as $upload) {
                        if (!\is_array($upload) && !\array_key_exists('tmp_name', (array) $upload)) {
                            throw new \InvalidArgumentException('$value must be an array normalized by the FileUploadNormalizer service.');
                        }

                        $arrTokens['form_'.$fieldName] = $upload['tmp_name'];
                        $arrFileNames[] = $upload['name'];
                    }
                }
            }
        }

        $arrTokens['filenames'] = implode($delimiter, $arrFileNames);

        $return = [];

        foreach ($arrTokens as $key => $token) {
            $return['##'.$key.'##'] = $token;
        }

        return $return;
    }

    /**
     * Flattens nested values, simple tokens cannot handle arrays.
     *
     * @param array<mixed> $tokens
     */
    private function flatten(mixed $value, string $key, array &$tokens, string $delimiter = ', '): void
    {
        if (\is_object($value)) {
            return;
        }

        if (!\is_array($value)) {
            $tokens[$key] = $value;

            return;
        }

        $isAssoc = ArrayUtil::isAssoc($value);
        $values = [];

        foreach ($value as $k => $v) {
            if ($isAssoc || \is_array($v)) {
                $this->flatten($v, $key.'_'.$k, $tokens);
            } else {
                $tokens[$key.'_'.$v] = '1';
                $values[] = $v;
            }
        }

        $tokens[$key] = implode($delimiter, $values);
    }

    /**
     * @param array<mixed> $formConfig
     * @param array<mixed> $postData
     *
     * @return array<mixed>
     *
     * @throws Exception
     */
    private function getLeadData(array $formConfig, array $postData): array
    {
        $leadData = [];
        $fields = $this->getFormFields((int) $formConfig['id'], (int) $formConfig['leadMain']);

        foreach ($fields as $field) {
            // In a slave form, the submitted name differs from the name in the main form
            if (!empty($postData[$field['postName']])) {
                $leadData[$field['name']] = $postData[$field['postName']];
            }
        }

        return $leadData;
    }

    /**
     * @return array<mixed>
     *
     * @throws Exception
     */
    private function getFormFields(int $formId, int $mainId): array
    {
        if ($mainId > 0) {
            return $this->db->fetchAllAssociative(
                <<<'SQL'
                        SELECT
                            main_field.*,
                            form_field.id AS field_id,
                            form_field.name AS postName
                        FROM tl_form_field form_field
                            LEFT JOIN tl_form_field main_field ON form_field.leadStore=main_field.id
                        WHERE
                            form_field.pid=?
                          AND main_field.pid=?
                          AND form_field.leadStore>0
                          AND main_field.leadStore='1'
                          AND form_field.invisible=0
                        ORDER BY main_field.sorting;
                    SQL,
                [$formId, $mainId],
            );
        }

        return $this->db->fetchAllAssociative(
            <<<'SQL'
                    SELECT
                        *,
                        id AS field_id,
                        name AS postName
                    FROM tl_form_field
                    WHERE pid=?
                      AND leadStore='1'
                      AND invisible=0
                    ORDER BY sorting
                SQL,
            [$formId],
        );
    }

    /**
     * Only the value an editor configured in a hidden field is executed, never a submitted one.
     * The query covers the fields of all steps of a multi page form.
     *
     * @param array<mixed> $submittedData
     * @param array<mixed> $config
     *
     * @return array<mixed>
     *
     * @throws Exception
     */
    private function replaceHiddenInsertTags(array $submittedData, int $formId, array $config): array
    {
        $prefix = $config['fpInsertTagPrefix'] ?? '' ?: '[[';
        $suffix = $config['fpInsertTagSuffix'] ?? '' ?: ']]';

        $fields = $this->db->fetchAllKeyValue("SELECT name, value FROM tl_form_field WHERE pid=? AND type='hidden' AND invisible=0", [$formId]);

        foreach ($fields as $name => $value) {
            $value = StringUtil::decodeEntities((string) $value);

            if (\array_key_exists($name, $submittedData) && str_starts_with($value, $prefix) && str_ends_with($value, $suffix)) {
                $submittedData[$name] = $this->insertTagParser->replaceInline(str_replace([$prefix, $suffix], ['{{', '}}'], $value));
            }
        }

        return $submittedData;
    }

    /**
     * @param FormManager $manager
     */
    private function getGeneratePdfWidget($manager): FormFieldModel|null // @phpstan-ignore-line
    {
        if (null !== $arrWidgets = $manager->getFieldsForStep($manager->getCurrentStep())) { // @phpstan-ignore-line
            foreach ($arrWidgets as $widget) {
                if (GeneratePdf::TYPE === $widget->type) {
                    return $widget;
                }
            }
        }

        return null;
    }

    /**
     * @return bool
     */
    private function isAssocArray(mixed $arr)
    {
        if (!\is_array($arr)) {
            return false;
        }

        if ([] === $arr) {
            return false;
        }

        return array_keys($arr) !== range(0, \count($arr) - 1);
    }
}
