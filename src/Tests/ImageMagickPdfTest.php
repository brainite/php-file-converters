<?php
/*
 * This file is part of the FileConverter package.
 *
 * (c) Greg Payne
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FileConverter\Tests;

use FileConverter\FileConverter;
use FileConverter\Util\Shell;

/**
 * Render the first page of a PDF to an image through the pdf->jpg path.
 *
 * The command test needs no binaries. The rendering tests are skipped when
 * ImageMagick, or the Ghostscript it reads PDFs with, is not installed.
 */
class ImageMagickPdfTest extends \PHPUnit\Framework\TestCase {
  protected $dir = NULL;

  protected function setUp(): void {
    $this->dir = sys_get_temp_dir() . '/fileconverter-test-' . uniqid();
    mkdir($this->dir, 0755, TRUE);
  }

  protected function tearDown(): void {
    if (isset($this->dir) && is_dir($this->dir)) {
      foreach (glob($this->dir . '/*') as $file) {
        unlink($file);
      }
      rmdir($this->dir);
    }
  }

  /**
   * Settings precede the PDF, -flatten follows it, and the PDF coder is named.
   */
  public function testPdfToJpgCommandOrder() {
    $words = $this->commandWords('pdf->jpg', '/tmp/in.pdf', '/tmp/out.jpg');

    $source = array_search('pdf:/tmp/in.pdf[0]', $words, TRUE);
    $this->assertNotFalse($source, implode(' ', $words));
    foreach (['-colorspace', '-define'] as $setting) {
      $at = array_search($setting, $words, TRUE);
      $this->assertNotFalse($at, "$setting is in the command.");
      $this->assertLessThan($source, $at, "$setting is set before the PDF is read.");
    }
    $flatten = array_search('-flatten', $words, TRUE);
    $this->assertNotFalse($flatten, '-flatten is in the command.');
    $this->assertGreaterThan($source, $flatten, 'The page is flattened after it is read.');
    $this->assertSame('/tmp/out.jpg', end($words));
  }

  /**
   * An image resize follows the image it resizes.
   */
  public function testResizeFollowsTheSource() {
    $fc = FileConverter::factory(FALSE);
    $engines = $fc->getEngines('jpg->png', NULL, FALSE);
    $configuration = $engines[0]->getConfiguration();
    $configuration['resize'] = '50%';
    $configuration['#final'] = TRUE;
    $fc->setConverter('jpg->png', $configuration);
    $engines = $fc->getEngines('jpg->png', NULL, FALSE);

    $destination = '/tmp/out.png';
    $words = $this->words($engines[0]->getConvertFileShell('/tmp/in.jpg', $destination));
    $source = array_search('/tmp/in.jpg', $words, TRUE);
    $resize = array_search('-resize', $words, TRUE);
    $this->assertNotFalse($source, implode(' ', $words));
    $this->assertNotFalse($resize, implode(' ', $words));
    $this->assertGreaterThan($source, $resize, 'The image is resized after it is read.');
  }

  /**
   * The first page of a two-page PDF becomes one image.
   */
  public function testPdfRendersFirstPage() {
    $fc = $this->converterOrSkip();
    $source = $this->dir . '/menu.pdf';
    file_put_contents($source, self::pdf(2));
    $destination = $this->dir . '/menu.jpg';

    $fc->convertFile($source, $destination);

    $this->assertFileExists($destination);
    $size = getimagesize($destination);
    $this->assertNotFalse($size, 'The output is an image.');
    $this->assertSame(IMAGETYPE_JPEG, $size[2]);
    // A 200 x 300 point page at the default 72 dpi.
    $this->assertSame([200, 300], [$size[0], $size[1]]);
  }

  /**
   * A file of another type named .pdf is refused, and leaves nothing behind.
   */
  public function testMisnamedFileIsRefused() {
    $fc = $this->converterOrSkip();
    $source = $this->dir . '/drawing.pdf';
    file_put_contents($source, '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10" fill="red"/></svg>');
    $destination = $this->dir . '/drawing.jpg';

    try {
      $fc->convertFile($source, $destination);
      $this->fail('A file that is not a PDF was rendered.');
    }
    catch (\ErrorException $e) {
      $this->assertNotSame('', $e->getMessage(), "The error carries ImageMagick's output.");
    }
    $this->assertFileDoesNotExist($destination);
  }

  /**
   * An empty output file is a failed conversion, and is removed.
   */
  public function testEmptyOutputIsAFailure() {
    // A stand-in for ImageMagick that writes an empty file to its last
    // argument, as ImageMagick can when it fails part way.
    $stub = $this->dir . '/empty-writer';
    file_put_contents($stub, "#!/bin/sh\nfor last; do :; done\n: > \"\$last\"\n");
    chmod($stub, 0755);
    $fc = FileConverter::factory(FALSE);
    $engines = $fc->getEngines('pdf->jpg', NULL, FALSE);
    $cmd = new \ReflectionProperty($engines[0], 'cmd');
    $cmd->setAccessible(TRUE);
    $cmd->setValue($engines[0], $stub);
    $source = $this->dir . '/menu.pdf';
    file_put_contents($source, self::pdf(1));
    $destination = $this->dir . '/menu.jpg';

    try {
      $engines[0]->convertFile($source, $destination);
      $this->fail('An empty output was accepted.');
    }
    catch (\ErrorException $e) {
      // Expected.
    }
    $this->assertFileDoesNotExist($destination);
    $this->assertSame([], glob($fc->getSetting('temp_dir') . '/file-converter-*.dest.jpg') ?: [], 'The empty output is removed.');
  }

  /**
   * A command still running at the time limit is stopped and fails.
   *
   * It runs in a process of its own, so no earlier test has cached the
   * lookup of `timeout`, which skipWithoutTimeout() requires to succeed.
   *
   * @runInSeparateProcess
   * @preserveGlobalState disabled
   */
  public function testTimeLimitStopsTheConversion() {
    $this->skipWithoutTimeout();
    $fc = FileConverter::factory(FALSE);
    $engines = $fc->getEngines('pdf->jpg', NULL, FALSE);
    $this->assertSame(120, $engines[0]->getConfiguration()['timeout'], 'The pdf->jpg route has a time limit by default.');
    $engine = $this->hangingEngine($fc, 'pdf->jpg', ['timeout' => 1]);
    $source = $this->dir . '/menu.pdf';
    file_put_contents($source, self::pdf(1));
    $destination = $this->dir . '/menu.jpg';

    $start = microtime(TRUE);
    try {
      $engine->convertFile($source, $destination);
      $this->fail('A conversion that outlived its time limit was accepted.');
    }
    catch (\ErrorException $e) {
      $this->assertStringContainsString('did not finish within 1 seconds', $e->getMessage());
    }
    $this->assertLessThan(15, microtime(TRUE) - $start, 'The command was stopped at the limit.');
    $this->assertFileDoesNotExist($destination);
  }

  /**
   * A route to an archive of pages is stopped at its limit and writes none.
   *
   * @runInSeparateProcess
   * @preserveGlobalState disabled
   */
  public function testTimeLimitStopsAPageArchive() {
    $this->skipWithoutTimeout();
    $fc = FileConverter::factory(FALSE);
    $engine = $this->hangingEngine($fc, 'pdf->zip/jpg', ['timeout' => 1]);
    $source = $this->dir . '/menu.pdf';
    file_put_contents($source, self::pdf(1));
    $destination = $this->dir . '/menu.zip';

    try {
      $engine->convertFile($source, $destination);
      $this->fail('A page archive that outlived its time limit was accepted.');
    }
    catch (\ErrorException $e) {
      $this->assertStringContainsString('did not finish within 1 seconds', $e->getMessage());
    }
    $this->assertFileDoesNotExist($destination);
  }

  /**
   * A page archive converts under a limit and holds the rendered pages.
   *
   * The archive's own `cd` and `zip` run outside the limit, so the archive
   * holds the pages and not the working directory.
   */
  public function testPageArchiveConvertsUnderALimit() {
    $fc = $this->converterOrSkip();
    $this->skipWithoutTimeout();
    $engines = $fc->getEngines('pdf->zip/jpg', NULL, FALSE);
    $configuration = ['timeout' => 60, '#final' => TRUE] + $engines[0]->getConfiguration();
    $fc->setConverter('pdf->zip/jpg', $configuration);
    $source = $this->dir . '/menu.pdf';
    file_put_contents($source, self::pdf(2));
    $destination = $this->dir . '/menu.zip';
    $cwd = getcwd();
    chdir($this->dir);
    file_put_contents($this->dir . '/unrelated.txt', 'not a page');
    try {
      $fc->convertFile($source, $destination, 'pdf->zip/jpg');
    }
    finally {
      chdir($cwd);
    }

    $zip = new \ZipArchive();
    $this->assertTrue($zip->open($destination) === TRUE, 'The archive opens.');
    $names = [];
    for ($i = 0; $i < $zip->numFiles; ++$i) {
      $names[] = $zip->getNameIndex($i);
    }
    $zip->close();
    sort($names);
    $this->assertSame(['page1.jpg', 'page2.jpg'], $names);
  }

  /**
   * Values that mean no limit give none, and numbers keep their value.
   *
   * @dataProvider getTimeLimits
   */
  public function testTimeLimitValues($value, $expected) {
    $fc = FileConverter::factory(FALSE);
    $engines = $fc->getEngines('pdf->jpg', NULL, FALSE);
    $fc->setConverter('pdf->jpg', ['timeout' => $value, '#final' => TRUE] + $engines[0]->getConfiguration());
    $engines = $fc->getEngines('pdf->jpg', NULL, FALSE);
    $method = new \ReflectionMethod($engines[0], 'getTimeout');
    $method->setAccessible(TRUE);
    $this->assertSame($expected, $method->invoke($engines[0]));
  }

  public static function getTimeLimits() {
    return [
      'null' => [NULL, NULL],
      'false' => [FALSE, NULL],
      'empty' => ['', NULL],
      'zero' => [0, NULL],
      'zero string' => ['0', NULL],
      'integer' => [120, 120],
      'numeric string' => [' 90 ', 90],
      'fraction' => ['1.5', 1.5],
    ];
  }

  /**
   * The exit status of timeout, not the time taken, says whether it stopped.
   *
   * A stand-in timeout takes longer than the limit, then exits with the
   * command's own status 0, so the conversion stands.
   *
   * @runInSeparateProcess
   * @preserveGlobalState disabled
   */
  public function testSlowRunThatTimeoutDidNotStopConverts() {
    $fc = FileConverter::factory(FALSE);
    $this->timeoutStandIn($fc, "shift 3\nsleep 1.5\n\"\$@\"\n");
    $engine = $this->standInEngine($fc, 'pdf->jpg', ['timeout' => 1], "echo done > \"\$last\"\n");
    $source = $this->dir . '/menu.pdf';
    file_put_contents($source, self::pdf(1));
    $destination = $this->dir . '/menu.jpg';

    $engine->convertFile($source, $destination);
    $this->assertStringEqualsFile($destination, "done\n");
  }

  /**
   * A kill before the limit fails the conversion, without blaming the limit.
   *
   * Status 137 also comes from a kill from elsewhere, such as the
   * out-of-memory killer. What the command wrote first may be partial, so it
   * is not accepted, and the message names the signal rather than the limit.
   *
   * @dataProvider getConversionsWithOutput
   * @runInSeparateProcess
   * @preserveGlobalState disabled
   */
  public function testEarlyKillFailsWithoutBlamingTheLimit($conversion, $destination, $status) {
    $fc = FileConverter::factory(FALSE);
    $this->timeoutStandIn($fc, "shift 3\n\"\$@\"\necho 'Ghostscript said this'\nexit $status\n");
    $engine = $this->standInEngine($fc, $conversion, ['timeout' => 60], "echo partial > \"\$last\"\n");
    $source = $this->dir . '/menu.pdf';
    file_put_contents($source, self::pdf(1));
    $destination = $this->dir . '/' . $destination;

    try {
      $engine->convertFile($source, $destination);
      $this->fail('Partial output of a killed conversion was accepted.');
    }
    catch (\ErrorException $e) {
      $this->assertStringContainsString('killed by signal ' . ($status - 128) . ' before its 60-second limit', $e->getMessage());
      $this->assertStringNotContainsString('did not finish within', $e->getMessage());
      $this->assertStringContainsString('Ghostscript said this', $e->getMessage());
    }
    $this->assertFileDoesNotExist($destination);
  }

  public static function getConversionsWithOutput() {
    return [
      'single image, killed' => ['pdf->jpg', 'menu.jpg', 137],
      'page archive, killed' => ['pdf->zip/jpg', 'menu.zip', 137],
      'single image, crashed' => ['pdf->jpg', 'menu.jpg', 139],
    ];
  }

  /**
   * A kill after the limit, timeout's own -k, is the limit stopping it.
   *
   * @runInSeparateProcess
   * @preserveGlobalState disabled
   */
  public function testKillAfterTheLimitIsTheLimit() {
    $fc = FileConverter::factory(FALSE);
    $this->timeoutStandIn($fc, "shift 3\n\"\$@\"\nsleep 1.2\necho 'Ghostscript said this'\nexit 137\n");
    $engine = $this->standInEngine($fc, 'pdf->jpg', ['timeout' => 1], "echo partial > \"\$last\"\n");
    $source = $this->dir . '/menu.pdf';
    file_put_contents($source, self::pdf(1));
    $destination = $this->dir . '/menu.jpg';

    try {
      $engine->convertFile($source, $destination);
      $this->fail('Partial output of a command killed at its limit was accepted.');
    }
    catch (\ErrorException $e) {
      $this->assertStringContainsString('did not finish within 1 seconds', $e->getMessage());
      $this->assertStringContainsString('Ghostscript said this', $e->getMessage());
    }
    $this->assertFileDoesNotExist($destination);
  }

  /**
   * A limit that cannot be applied is noted in the converter's log.
   *
   * @runInSeparateProcess
   * @preserveGlobalState disabled
   */
  public function testUnappliedLimitIsLogged() {
    $fc = FileConverter::factory(FALSE);
    $this->timeoutStandIn($fc, "exit 1\n", 'BusyBox v1.37.0 multi-call binary.');
    $engine = $this->standInEngine($fc, 'pdf->jpg', ['timeout' => 1], "echo done > \"\$last\"\n");
    $source = $this->dir . '/menu.pdf';
    file_put_contents($source, self::pdf(1));

    $engine->convertFile($source, $this->dir . '/menu.jpg');
    $logged = array_column($fc->getLogs(), 'data', 'title');
    $this->assertStringContainsString('runs without its 1-second limit', $logged['ImageMagick'] ?? '');
  }

  /**
   * Only a coreutils timeout, GNU or uutils, is used to enforce a limit.
   *
   * @dataProvider getTimeoutVersions
   * @runInSeparateProcess
   * @preserveGlobalState disabled
   */
  public function testOnlyCoreutilsTimeoutIsUsed($version, $used) {
    $stub = $this->dir . '/timeout';
    file_put_contents($stub, "#!/bin/sh\necho " . escapeshellarg($version) . "\n");
    chmod($stub, 0755);
    $fc = FileConverter::factory(FALSE);
    $fc->setSetting('alias', ['timeout' => $stub]);
    $engines = $fc->getEngines('pdf->jpg', NULL, FALSE);
    $method = new \ReflectionMethod($engines[0], 'getCoreutilsTimeout');
    $method->setAccessible(TRUE);
    $this->assertSame($used ? realpath($stub) : NULL, $method->invoke($engines[0]));
  }

  public static function getTimeoutVersions() {
    return [
      'GNU' => ['timeout (GNU coreutils) 9.7', TRUE],
      'uutils' => ['timeout (uutils coreutils) 0.10.0', TRUE],
      'BusyBox' => ['BusyBox v1.37.0 (2025-01-01 00:00:00 UTC) multi-call binary.', FALSE],
    ];
  }

  /**
   * A time limit that is not a number of seconds is refused, not dropped.
   */
  public function testMistypedTimeLimitIsRefused() {
    $fc = FileConverter::factory(FALSE);
    $engine = $this->hangingEngine($fc, 'pdf->jpg', ['timeout' => '2m']);
    $source = $this->dir . '/menu.pdf';
    file_put_contents($source, self::pdf(1));

    $before = glob($fc->getSetting('temp_dir') . '/file-converter-*') ?: [];
    try {
      $engine->convertFile($source, $this->dir . '/menu.jpg');
      $this->fail('A mistyped time limit was accepted.');
    }
    catch (\ErrorException $e) {
      $this->assertStringContainsString("'timeout' setting must be a number of seconds", $e->getMessage());
    }
    $after = glob($fc->getSetting('temp_dir') . '/file-converter-*') ?: [];
    $this->assertSame($before, $after, 'No temporary copy of the source is left behind.');
  }

  /**
   * A PDF route to an archive of pages fails when no page was rendered.
   */
  public function testMisnamedFileToPagesIsRefused() {
    $fc = $this->converterOrSkip();
    $source = $this->dir . '/drawing.pdf';
    file_put_contents($source, '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10" fill="red"/></svg>');

    $this->expectException(\ErrorException::class);
    $fc->convertFile($source, $this->dir . '/drawing.zip', 'pdf->zip/jpg');
  }

  /**
   * Skips a test where coreutils `timeout` cannot be run.
   */
  protected function skipWithoutTimeout() {
    // Decide apart from the engine, so a broken lookup fails rather than
    // skips, then require the engine to find the same timeout.
    $version = PHP_OS_FAMILY === 'Windows' ? '' : (string) shell_exec('timeout --version 2>&1');
    if (!preg_match('@\\(\\S*\\s*coreutils\\)@', $version)) {
      $this->markTestSkipped('coreutils timeout is not installed.');
    }
    $engines = FileConverter::factory(FALSE)->getEngines('pdf->jpg', NULL, FALSE);
    $method = new \ReflectionMethod($engines[0], 'getCoreutilsTimeout');
    $method->setAccessible(TRUE);
    $this->assertNotNull($method->invoke($engines[0]), 'The engine finds the coreutils timeout.');
  }

  /**
   * Points the converter's timeout at a stand-in.
   *
   * The stand-in answers --version with the given text and otherwise runs
   * the given body with timeout's arguments: -k, its delay, the limit, then
   * the command.
   */
  protected function timeoutStandIn(FileConverter $fc, $body, $version = 'timeout (GNU coreutils) 9.7') {
    $stub = $this->dir . '/timeout';
    file_put_contents($stub, "#!/bin/sh\nif [ \"\$1\" = --version ]; then echo " . escapeshellarg($version) . "; exit 0; fi\n" . $body);
    chmod($stub, 0755);
    $fc->setSetting('alias', ['timeout' => $stub]);
  }

  /**
   * Returns an engine whose ImageMagick is a stand-in that hangs.
   *
   * The stand-in writes part of its output to its last argument and then
   * sleeps, as a render can on a PDF Ghostscript stalls on.
   */
  protected function hangingEngine(FileConverter $fc, $conversion, array $overrides) {
    return $this->standInEngine($fc, $conversion, $overrides, "echo partial > \"\$last\"\nsleep 30\n");
  }

  /**
   * Returns an engine whose ImageMagick is a shell stand-in.
   *
   * The stand-in's body runs with $last set to the output path.
   */
  protected function standInEngine(FileConverter $fc, $conversion, array $overrides, $body) {
    $stub = $this->dir . '/stand-in';
    file_put_contents($stub, "#!/bin/sh\nfor last; do :; done\n" . $body);
    chmod($stub, 0755);
    $engines = $fc->getEngines($conversion, NULL, FALSE);
    $configuration = $overrides + $engines[0]->getConfiguration();
    $configuration['#final'] = TRUE;
    $fc->setConverter($conversion, $configuration);
    $engines = $fc->getEngines($conversion, NULL, FALSE);
    $cmd = new \ReflectionProperty($engines[0], 'cmd');
    $cmd->setAccessible(TRUE);
    $cmd->setValue($engines[0], $stub);
    return $engines[0];
  }

  /**
   * Returns a converter whose pdf->jpg engine can run, or skips the test.
   */
  protected function converterOrSkip() {
    $fc = FileConverter::factory(FALSE);
    // Find binaries by their resolved names, so ImageMagick 7 runs as
    // `magick`, which refuses an operator before the image it acts on. The
    // engine caches the path it first finds, so this holds where these tests
    // are the first to look for ImageMagick.
    $fc->setSetting('env_path', '/usr/local/bin:/usr/bin:/bin');
    $engines = $fc->getEngines('pdf->jpg', NULL, FALSE);
    if (!$engines[0]->isAvailable()) {
      $this->markTestSkipped('ImageMagick is not installed.');
    }
    if (trim((string) shell_exec('command -v gs')) === '') {
      $this->markTestSkipped('Ghostscript is not installed.');
    }
    return $fc;
  }

  /**
   * Returns the words of an engine's command for a conversion.
   */
  protected function commandWords($conversion, $source, $destination) {
    $fc = FileConverter::factory(FALSE);
    $engines = $fc->getEngines($conversion, NULL, FALSE);
    $this->assertEquals('FileConverter\Engine\Convert\ImageMagick', get_class($engines[0]));
    return $this->words($engines[0]->getConvertFileShell($source, $destination));
  }

  /**
   * Splits a command built of strings and Shell parts into its words.
   */
  protected function words(array $parts) {
    $words = [];
    foreach ($parts as $part) {
      $rendered = $part instanceof Shell ? $part->render() : (string) $part;
      foreach (preg_split('@\s+@', trim($rendered)) as $word) {
        if ($word !== '') {
          $words[] = trim($word, "'");
        }
      }
    }
    return $words;
  }

  /**
   * Builds a PDF of plain 200 x 300 point pages, each with one filled box.
   */
  protected static function pdf($pages) {
    $objects = [
      1 => '<< /Type /Catalog /Pages 2 0 R >>',
    ];
    $kids = [];
    for ($i = 0; $i < $pages; ++$i) {
      $page = 3 + 2 * $i;
      $kids[] = "$page 0 R";
      $stream = '0.2 0.4 0.8 rg 20 20 160 260 re f';
      $objects[$page] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 300] /Contents ' . ($page + 1) . ' 0 R >>';
      $objects[$page + 1] = '<< /Length ' . strlen($stream) . " >>\nstream\n$stream\nendstream";
    }
    $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $pages . ' >>';
    ksort($objects);

    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objects as $id => $body) {
      $offsets[$id] = strlen($pdf);
      $pdf .= "$id 0 obj\n$body\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= 'xref' . "\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
    foreach ($offsets as $offset) {
      $pdf .= sprintf("%010d 00000 n \n", $offset);
    }
    $pdf .= 'trailer' . "\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    return $pdf;
  }

}
