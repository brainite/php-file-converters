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
    $fc = FileConverter::factory(FALSE);
    $engines = $fc->getEngines('pdf->jpg', NULL, FALSE);
    $this->assertEquals('FileConverter\Engine\Convert\ImageMagick', get_class($engines[0]));

    $destination = '/tmp/out.jpg';
    $parts = $engines[0]->getConvertFileShell('/tmp/in.pdf', $destination);
    $words = array();
    foreach ($parts as $part) {
      $rendered = $part instanceof Shell ? $part->render() : (string) $part;
      foreach (preg_split('@\s+@', trim($rendered)) as $word) {
        if ($word !== '') {
          $words[] = trim($word, "'");
        }
      }
    }

    $source = array_search('pdf:/tmp/in.pdf[0]', $words, TRUE);
    $this->assertNotFalse($source, implode(' ', $words));
    $this->assertLessThan($source, array_search('-colorspace', $words, TRUE), 'The colorspace is set before the PDF is read.');
    $this->assertLessThan($source, array_search('-define', $words, TRUE), 'The cropbox is set before the PDF is read.');
    $this->assertGreaterThan($source, array_search('-flatten', $words, TRUE), 'The page is flattened after it is read.');
    $this->assertSame('/tmp/out.jpg', end($words));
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
    $this->assertSame(array(200, 300), array($size[0], $size[1]));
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
   * Returns a converter whose pdf->jpg engine can run, or skips the test.
   */
  protected function converterOrSkip() {
    $fc = FileConverter::factory(FALSE);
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
   * Builds a PDF of plain 200 x 300 point pages, each with one filled box.
   */
  protected static function pdf($pages) {
    $objects = array(
      1 => '<< /Type /Catalog /Pages 2 0 R >>',
    );
    $kids = array();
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
    $offsets = array();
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
