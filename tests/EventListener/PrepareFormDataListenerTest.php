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

use Cgoit\FormFillPdfBundle\EventListener\PrepareFormDataListener;
use Cgoit\FormFillPdfBundle\Tests\ContaoTestCase;
use Cgoit\FormFillPdfBundle\Widget\GeneratePdf;
use Contao\CoreBundle\InsertTag\InsertTagParser;
use Contao\File;
use Contao\Form;
use Contao\FormFieldModel;
use Contao\FormModel;
use Contao\Model;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * pdftk is replaced by a shell script in the PATH which records its arguments and the XFDF data.
 */
final class PrepareFormDataListenerTest extends ContaoTestCase
{
    private const string TEMPLATE_UUID = '11111111-1111-1111-1111-111111111111';

    private const string FOLDER_UUID = '22222222-2222-2222-2222-222222222222';

    private const string PDF_CONTENT = '%PDF-fake';

    private string $projectDir;

    private string $path;

    /**
     * @var list<string>
     */
    private array $errors = [];

    /**
     * @var list<string>
     */
    private array $replaced = [];

    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();

        $this->errors = [];
        $this->replaced = [];

        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement("CREATE TABLE tl_form_field (id INTEGER PRIMARY KEY, pid INTEGER, type TEXT DEFAULT 'text', name TEXT, value TEXT DEFAULT '', leadStore TEXT DEFAULT '', invisible INTEGER DEFAULT 0, sorting INTEGER DEFAULT 0)");

        $this->projectDir = sys_get_temp_dir().'/fp-test-'.bin2hex(random_bytes(6));
        $this->path = (string) getenv('PATH');

        $fs = new Filesystem();
        $fs->mkdir([$this->projectDir.'/files/out', $this->projectDir.'/bin']);
        $fs->dumpFile($this->projectDir.'/files/template.pdf', self::PDF_CONTENT);

        $log = escapeshellarg($this->projectDir);
        $pdfContent = self::PDF_CONTENT;

        $fs->dumpFile(
            $this->projectDir.'/bin/pdftk',
            <<<SH
                #!/bin/sh
                echo "\$@" >> $log/args.log
                [ -f $log/fail ] && { echo 'broken template' >&2; exit 1; }
                while [ \$# -gt 0 ]; do
                    case "\$1" in
                        fill_form) cp "\$2" $log/data.xfdf ;;
                        output) printf '%s' '$pdfContent' > "\$2" ;;
                    esac
                    shift
                done
                SH,
        );

        $fs->chmod($this->projectDir.'/bin/pdftk', 0o755);

        putenv('PATH='.$this->projectDir.'/bin:'.$this->path);

        $this->container->setParameter('kernel.project_dir', $this->projectDir);
        $this->container->setParameter('kernel.charset', 'UTF-8');
        $this->container->setParameter('contao.upload_path', 'files');

        $logger = $this->createStub(LoggerInterface::class);
        $logger
            ->method('error')
            ->willReturnCallback(
                function (string $message): void {
                    $this->errors[] = $message;
                },
            )
        ;

        $this->container->set('monolog.logger.contao.general', $logger);

        $GLOBALS['TL_ADMIN_EMAIL'] = 'admin@example.com';

        $this->createFileModel(self::TEMPLATE_UUID, 'files/template.pdf');
        $this->createFileModel(self::FOLDER_UUID, 'files/out');
    }

    protected function tearDown(): void
    {
        putenv('PATH='.$this->path);
        (new Filesystem())->remove($this->projectDir);

        parent::tearDown();
    }

    public function testDoesNothingIfFillingIsDisabled(): void
    {
        $submitted = ['name' => 'Jane'];
        $files = [];

        $this->createListener()($submitted, [], [], $this->createForm([$this->config()], ''), $files);

        $this->assertSame([], $files);
        $this->assertFileDoesNotExist($this->projectDir.'/args.log');
    }

    public function testFillsThePdfAndAddsItToTheFiles(): void
    {
        $this->expectOutputFile('doc.pdf');

        $submitted = ['name' => 'Jane', 'colors' => ['red', 'blue']];
        $files = [];

        $this->createListener()($submitted, [], [], $this->createForm([$this->config()]), $files);

        $this->assertSame([], $this->errors);
        $this->assertSame('doc.pdf', $files['contract']['name']);
        $this->assertSame($this->projectDir.'/files/out/doc.pdf', $files['contract']['tmp_name']);
        $this->assertSame(\strlen(self::PDF_CONTENT), $files['contract']['size']);
        $this->assertFileExists($this->projectDir.'/files/out/doc.pdf');
        $this->assertArrayNotHasKey('leads-fp-id', $submitted);

        $xfdf = (string) file_get_contents($this->projectDir.'/data.xfdf');
        $this->assertStringContainsString('##form_name##', $xfdf);
        $this->assertStringContainsString('Jane', $xfdf);
        $this->assertSame('red, blue', $this->pdfField('form_colors'));
        $this->assertSame('1', $this->pdfField('form_colors_blue'));
        $this->assertStringNotContainsString('flatten', (string) file_get_contents($this->projectDir.'/args.log'));
    }

    public function testPassesFlattenAndMarksTheLeadStore(): void
    {
        $this->expectOutputFile('doc.pdf');

        $submitted = [];
        $files = [];
        $config = $this->config(['fpFlatten' => '1', 'fpLeadStore' => '1']);

        $this->createListener()($submitted, [], [], $this->createForm([$config]), $files);

        $this->assertStringContainsString('flatten', (string) file_get_contents($this->projectDir.'/args.log'));
        $this->assertArrayHasKey('leads-fp-id', $submitted);
    }

    public function testLogsAnErrorIfPdftkFails(): void
    {
        (new Filesystem())->touch($this->projectDir.'/fail');

        $submitted = [];
        $files = [];

        $this->createListener()($submitted, [], [], $this->createForm([$this->config()]), $files);

        $this->assertSame([], $files);
        $this->assertCount(1, $this->errors);
        $this->assertStringContainsString('broken template', $this->errors[0]);
    }

    public function testReplacesTokensInTheFileNameAndSanitizesIt(): void
    {
        $this->expectOutputFile('Order_Jane-Doe.pdf');

        $submitted = ['name' => 'Jane/Doe'];
        $files = [];

        $this->createListener()($submitted, [], [], $this->createForm([$this->config(['fpNameTemplate' => 'Order ##form_name##'])]), $files);

        $this->assertSame('Order_Jane-Doe.pdf', $files['contract']['name']);
    }

    public function testDoesNotOverwriteExistingFiles(): void
    {
        (new Filesystem())->touch($this->projectDir.'/files/out/doc.pdf');
        (new Filesystem())->touch($this->projectDir.'/files/out/doc__2.pdf');
        $this->expectOutputFile('doc__3.pdf');

        $submitted = [];
        $files = [];

        $this->createListener()($submitted, [], [], $this->createForm([$this->config(['fpDoNotOverwrite' => '1'])]), $files);

        $this->assertSame('doc__3.pdf', $files['contract']['name']);
    }

    public function testReplacesTheInsertTagConfiguredInAHiddenField(): void
    {
        $this->expectOutputFile('doc.pdf');

        $this->addField('today', 'hidden', '[[date::Y]]');
        $this->addField('message', 'text');

        // The submitted value of the hidden field is manipulated
        $submitted = ['today' => '[[env::secret]]', 'message' => '[[date::Y]]'];
        $files = [];

        $this->createListener()($submitted, [], [], $this->createForm([$this->config()]), $files);

        $this->assertSame('2030', $this->pdfField('form_today'));
        $this->assertSame('[[date::Y]]', $this->pdfField('form_message'));
        $this->assertSame(['{{date::Y}}', 'doc'], $this->replaced);
        $this->assertSame('[[env::secret]]', $submitted['today']);
    }

    public function testKeepsTheSubmittedValueOfAHiddenFieldWithoutInsertTag(): void
    {
        $this->expectOutputFile('doc.pdf');

        $this->addField('source', 'hidden', '');

        $submitted = ['source' => '[[date::Y]]'];
        $files = [];

        $this->createListener()($submitted, [], [], $this->createForm([$this->config()]), $files);

        $this->assertSame('[[date::Y]]', $this->pdfField('form_source'));
    }

    #[TestWith(['', '', '[[date::Y]]'])]
    #[TestWith(['<<', '>>', '<<date::Y>>'])]
    public function testUsesTheConfiguredInsertTagDelimiters(string $prefix, string $suffix, string $value): void
    {
        $this->expectOutputFile('doc.pdf');

        $this->addField('today', 'hidden', $value);

        $submitted = ['today' => $value];
        $files = [];
        $config = $this->config(['fpInsertTagPrefix' => $prefix, 'fpInsertTagSuffix' => $suffix]);

        $this->createListener()($submitted, [], [], $this->createForm([$config]), $files);

        $this->assertSame('2030', $this->pdfField('form_today'));
    }

    public function testDecodesEntitiesWithoutExecutingThem(): void
    {
        $this->expectOutputFile('doc.pdf');

        $submitted = ['message' => '&#123;&#123;date::Y&#125;&#125; &#40;x&#41;'];
        $files = [];

        $this->createListener()($submitted, [], [], $this->createForm([$this->config()]), $files);

        $this->assertSame('{{date::Y}} (x)', $this->pdfField('form_message'));
        $this->assertSame(['doc'], $this->replaced);
    }

    /**
     * The alias stands in for terminal42/contao-leads, which is not installed.
     */
    #[RunInSeparateProcess]
    #[TestWith([0])]
    #[TestWith([9])]
    public function testGeneratesTheLeadTokens(int $leadMain): void
    {
        class_alias(self::class, 'Terminal42\LeadsBundle\Terminal42LeadsBundle');
        $this->expectOutputFile('doc.pdf');

        if ($leadMain) {
            $this->db->insert('tl_form_field', ['id' => 1, 'pid' => $leadMain, 'name' => 'lastname', 'leadStore' => '1']);
            $this->db->insert('tl_form_field', ['id' => 2, 'pid' => 1, 'name' => 'nachname', 'leadStore' => '1']);
        } else {
            $this->db->insert('tl_form_field', ['id' => 1, 'pid' => 1, 'name' => 'lastname', 'leadStore' => '1']);
        }

        $submitted = [$leadMain ? 'nachname' : 'lastname' => 'Doe'];
        $files = [];

        $this->createListener()($submitted, [], [], $this->createForm([$this->config()], '1', ['leadEnabled' => '1', 'leadMain' => $leadMain]), $files);

        $this->assertSame('Doe', $this->pdfField('lead_lastname'));
    }

    public function testSkipsAStepWithoutWidgetWhichIsNotTheLastOne(): void
    {
        $submitted = ['name' => 'Jane'];
        $files = [];

        $this->createListener($this->formManagerFactory(false, []))($submitted, [], [], $this->createForm([$this->config()]), $files);

        $this->assertFileDoesNotExist($this->projectDir.'/args.log');
    }

    public function testFillsOnlyTheConfigsOfTheWidgetWithTheDataOfAllSteps(): void
    {
        $this->expectOutputFile('doc.pdf');

        $widget = $this->createModel(FormFieldModel::class, ['id' => 5, 'type' => GeneratePdf::TYPE, 'fpConfigs' => serialize(['contract'])]);
        $submitted = [];
        $files = [];
        $form = $this->createForm([$this->config(), $this->config(['fpName' => 'other', 'fpNameTemplate' => 'other'])]);

        $this->createListener($this->formManagerFactory(false, [$widget]))($submitted, [], [], $form, $files);

        $this->assertSame(['contract'], array_keys($files));
        $this->assertStringContainsString('from-step-1', (string) file_get_contents($this->projectDir.'/data.xfdf'));
    }

    /**
     * @param array<string, string> $override
     */
    #[TestWith([[], 'preview'])]
    #[TestWith([['fpPreviewFolder' => 'vorschau'], 'vorschau'])]
    #[TestWith([['fpPreviewFolder' => '../..'], '-'])]
    public function testStoresPreviewsInASubFolder(array $override, string $folder): void
    {
        $this->expectOutputFile($folder.'/doc.pdf');

        $widget = $this->createModel(FormFieldModel::class, ['id' => 5, 'type' => GeneratePdf::TYPE, 'fpConfigs' => serialize(['contract'])]);
        $submitted = [];
        $files = [];
        $form = $this->createForm([$this->config(['fpPreviewRetention' => '24'] + $override)]);

        $this->createListener($this->formManagerFactory(false, [$widget]))($submitted, [], [], $form, $files);

        $this->assertSame($this->projectDir.'/files/out/'.$folder.'/doc.pdf', $files['contract']['tmp_name']);
        $this->assertFileExists($files['contract']['tmp_name']);
    }

    /**
     * The widget selects only "contract", but the preview of "other" must not end up in the final submission.
     */
    public function testRegeneratesAllPdfsWithPreviewsOnTheLastStep(): void
    {
        $this->expectOutputFile('doc.pdf');

        $this->createFileModel('44444444-4444-4444-4444-444444444444', 'files/out/other.pdf', $this->pdfHash());

        $widget = $this->createModel(FormFieldModel::class, ['id' => 5, 'type' => GeneratePdf::TYPE, 'fpConfigs' => serialize(['contract'])]);
        $submitted = [];
        $files = [];

        $form = $this->createForm([
            $this->config(['fpPreviewRetention' => '24']),
            $this->config(['fpName' => 'other', 'fpNameTemplate' => 'other', 'fpPreviewRetention' => '24']),
        ]);

        $this->createListener($this->formManagerFactory(true, [$widget]))($submitted, [], [], $form, $files);

        $this->assertSame($this->projectDir.'/files/out/doc.pdf', $files['contract']['tmp_name']);
        $this->assertSame($this->projectDir.'/files/out/other.pdf', $files['other']['tmp_name']);
    }

    private function createListener(object|null $formManagerFactory = null): PrepareFormDataListener
    {
        $insertTagParser = $this->createStub(InsertTagParser::class);
        $insertTagParser
            ->method('replaceInline')
            ->willReturnCallback(
                function (string $input): string {
                    $this->replaced[] = $input;

                    return str_replace('{{date::Y}}', '2030', $input);
                },
            )
        ;

        return new PrepareFormDataListener(
            $this->projectDir,
            $this->db,
            $insertTagParser,
            $formManagerFactory,
        );
    }

    private function addField(string $name, string $type, string $value = ''): void
    {
        $this->db->insert('tl_form_field', ['pid' => 1, 'type' => $type, 'name' => $name, 'value' => $value]);
    }

    /**
     * Not parsed as XML, because the binary UUIDs of the form configuration make the file invalid.
     */
    private function pdfField(string $token): string|null
    {
        $xfdf = (string) file_get_contents($this->projectDir.'/data.xfdf');
        $pattern = '~<field name="##'.preg_quote($token, '~').'##">\s*<value>(.*?)</value>~s';

        return preg_match($pattern, $xfdf, $match) ? htmlspecialchars_decode($match[1], ENT_XML1) : null;
    }

    /**
     * Dbafs::addResource() returns the registered model if the hash matches, so it
     * does not have to write to the database.
     */
    private function expectOutputFile(string $name): void
    {
        // Contao 5 and 6 use different hash algorithms
        $this->createFileModel('33333333-3333-3333-3333-333333333333', 'files/out/'.$name, $this->pdfHash());
    }

    private function pdfHash(): string
    {
        (new Filesystem())->dumpFile($this->projectDir.'/hash.pdf', self::PDF_CONTENT);

        return (new File('hash.pdf'))->hash;
    }

    /**
     * @param array<string, string> $override
     *
     * @return array<string, mixed>
     */
    private function config(array $override = []): array
    {
        return array_merge(
            [
                'fpName' => 'contract',
                'fpTemplate' => hex2bin(str_replace('-', '', self::TEMPLATE_UUID)),
                'fpTargetFolder' => hex2bin(str_replace('-', '', self::FOLDER_UUID)),
                'fpNameTemplate' => 'doc',
            ],
            $override,
        );
    }

    /**
     * @param list<array<string, mixed>> $configs
     * @param array<string, mixed>       $override
     */
    private function createForm(array $configs, string $fpFill = '1', array $override = []): Form
    {
        $data = array_merge(['id' => 1, 'fpFill' => $fpFill, 'fpConfigs' => serialize($configs), 'leadEnabled' => ''], $override);
        $model = $this->createModel(FormModel::class, $data);

        $form = (new \ReflectionClass(Form::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Form::class, 'arrData'))->setValue($form, $data);
        (new \ReflectionProperty(Form::class, 'objModel'))->setValue($form, $model);

        return $form;
    }

    /**
     * Stands in for terminal42/contao-mp_forms, which is not installed.
     *
     * @param list<Model> $widgets
     */
    private function formManagerFactory(bool $isLastStep, array $widgets): object
    {
        $manager = new readonly class($isLastStep, $widgets) {
            /**
             * @param list<Model> $widgets
             */
            public function __construct(
                private bool $isLastStep,
                private array $widgets,
            ) {
            }

            public function isValidFormFieldCombination(): bool
            {
                return true;
            }

            public function isLastStep(): bool
            {
                return $this->isLastStep;
            }

            public function getCurrentStep(): int
            {
                return 1;
            }

            /**
             * @return list<Model>
             */
            public function getFieldsForStep(int $step): array
            {
                return $this->widgets;
            }

            public function getDataOfAllSteps(): object
            {
                return new class {
                    /**
                     * @return array<mixed>
                     */
                    public function getAllSubmitted(): array
                    {
                        return ['first' => 'from-step-1'];
                    }

                    /**
                     * @return array<mixed>
                     */
                    public function getAllLabels(): array
                    {
                        return [];
                    }

                    /**
                     * @return array<mixed>
                     */
                    public function getAllFiles(): array
                    {
                        return [];
                    }
                };
            }
        };

        return new readonly class($manager) {
            public function __construct(private object $manager)
            {
            }

            public function forFormId(int $id): object
            {
                return $this->manager;
            }
        };
    }
}
