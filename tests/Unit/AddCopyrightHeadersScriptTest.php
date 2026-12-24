<?php

/**
 * Copyright-header inserter shape anchors.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * anidb-070 — the header tool must obey the law it enforces, and that claim
 * needs an anchor that cannot be satisfied by its own template.
 *
 * `scripts/add-copyright-headers.php` skips any file whose contents contain
 * `detain@interserver.net`, and the tool carries that address inside the
 * heredoc it uses as the header template. So a naive "does the script contain
 * a copyright line" test is green for the wrong reason forever: the template
 * string satisfies it whether or not the file was ever stamped. The honest
 * anchor is positional — the stamp must be the file's FIRST docblock, sitting
 * before `declare(strict_types=1);`, which is the shape every other PHP file
 * in this repository uses and the shape a template buried in the body can
 * never produce.
 *
 * The rest of the suite runs the tool by execution against a scratch
 * directory (never against the repo, so a bug cannot rewrite tracked source)
 * and pins the three behaviours the rules rely on: a headerless file gets
 * stamped, the summary is derived from the file's own docblock, and a second
 * pass changes nothing.
 *
 * @internal
 */
final class AddCopyrightHeadersScriptTest extends TestCase
{
    private const SCRIPT = __DIR__ . '/../../scripts/add-copyright-headers.php';

    private string $workDir = '';

    protected function setUp(): void
    {
        $dir = sys_get_temp_dir() . '/anidb-headers-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0o700, true), 'temp dir for the header fixtures');
        $this->workDir = $dir;
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->workDir . '/*') as $file) {
            if (is_string($file) && is_file($file)) {
                unlink($file);
            }
        }

        if (is_dir($this->workDir)) {
            rmdir($this->workDir);
        }

        $this->workDir = '';

        parent::tearDown();
    }

    /**
     * The self-stamp, anchored on shape rather than on a substring the tool
     * contains by design.
     */
    public function testTheToolCarriesItsOwnCopyrightStamp(): void
    {
        $source = (string) file_get_contents(self::SCRIPT);

        $declarePos  = strpos($source, 'declare(strict_types=1);');
        $copyrightAt = $source === false || $declarePos === false ? false : strpos($source, '@copyright 2026 Joe Huss <detain@interserver.net>');
        $licenseAt   = $source === false || $declarePos === false ? false : strpos($source, '@license');

        self::assertNotFalse($declarePos, 'the script must declare strict types');
        self::assertNotFalse($copyrightAt, 'the header tool carries no @copyright stamp');
        self::assertNotFalse($licenseAt, 'the header tool carries no @license stamp');

        // The stamp precedes the declare; the heredoc template follows it.
        self::assertLessThan($declarePos, $copyrightAt, 'the @copyright must be in the file header, not only in the template');
        self::assertLessThan($declarePos, $licenseAt, 'the @license must be in the file header, not only in the template');

        // And it must be the first docblock in the file, i.e. the header block.
        $firstDocblock = self::firstDocblock($source);
        self::assertStringContainsString('@copyright 2026 Joe Huss <detain@interserver.net>', $firstDocblock);
        self::assertStringContainsString('@license', $firstDocblock);
    }

    public function testItStampsAFileThatLacksAHeader(): void
    {
        $target = $this->workDir . '/Bare.php';
        self::assertNotFalse(file_put_contents(
            $target,
            "<?php\n\n/**\n * Bare widget for the header fixture.\n */\n\ndeclare(strict_types=1);\n\nfinal class BareWidget\n{\n}\n",
        ));

        $run = $this->runTool($this->workDir);

        self::assertSame(0, $run['exit'], 'the inserter exited non-zero: ' . $run['output']);
        self::assertStringContainsString('Processed: 1', $run['output']);

        $stamped = (string) file_get_contents($target);
        self::assertStringContainsString('@copyright 2026 Joe Huss <detain@interserver.net>', $stamped);
        self::assertStringContainsString('@license   MIT', $stamped);

        // The summary line is derived from the file's own docblock, not a placeholder.
        self::assertStringContainsString(' * Bare widget for the header fixture', $stamped);
        self::assertStringNotContainsString('Source file ', $stamped, 'a file with a docblock must not take the name-derived fallback');

        // The stamp lands after <?php and before declare(strict_types=1);.
        $phpOpen  = strpos($stamped, '<?php');
        $declare  = strpos($stamped, 'declare(strict_types=1);');
        $copyright = strpos($stamped, '@copyright');
        self::assertLessThan((int) $declare, (int) $copyright);
        self::assertLessThan((int) $copyright, (int) $phpOpen);
    }

    public function testASecondPassChangesNothing(): void
    {
        $target = $this->workDir . '/Twice.php';
        $body   = "<?php\n\n/**\n * Twice-run fixture.\n */\n\ndeclare(strict_types=1);\n\nfinal class TwiceWidget\n{\n}\n";
        self::assertNotFalse(file_put_contents($target, $body));

        $this->runTool($this->workDir);
        $afterFirst = (string) file_get_contents($target);

        $second = $this->runTool($this->workDir);

        self::assertSame(0, $second['exit'], 'the second pass exited non-zero: ' . $second['output']);
        self::assertStringContainsString('Processed: 0', $second['output'], 'a stamped file must not be stamped again');
        self::assertStringContainsString('Skipped (already have copyright or non-PHP): 1', $second['output']);
        self::assertSame($afterFirst, (string) file_get_contents($target), 'the tool is not idempotent');
    }

    public function testItWarnsAndFallsBackWhenThereIsNoDocblockToDeriveFrom(): void
    {
        $target = $this->workDir . '/NoDoc.php';
        self::assertNotFalse(file_put_contents(
            $target,
            "<?php\n\ndeclare(strict_types=1);\n\nfinal class NoDocWidget\n{\n}\n",
        ));

        $run = $this->runTool($this->workDir);

        self::assertSame(0, $run['exit'], 'the inserter exited non-zero: ' . $run['output']);
        self::assertStringContainsString('WARN:', $run['output'], 'a file with no docblock must warn rather than pass silently');
        self::assertStringContainsString('NoDoc', (string) file_get_contents($target));
    }

    /**
     * @return array{exit: int, output: string}
     */
    private function runTool(string $dir): array
    {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $pipes       = [];
        $process     = proc_open(
            ['php', self::SCRIPT, $dir],
            $descriptors,
            $pipes,
        );

        self::assertNotFalse($process, 'could not start the header inserter');

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'output' => $stdout . $stderr];
    }

    /**
     * The first `/** ... *\/` docblock in the source, comment tokens only.
     */
    private static function firstDocblock(string $source): string
    {
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && $token[0] === T_DOC_COMMENT) {
                return (string) $token[1];
            }
        }

        return '';
    }
}
