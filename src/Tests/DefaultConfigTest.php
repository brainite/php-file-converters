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

class DefaultConfigTest extends \PHPUnit\Framework\TestCase {
  /**
   * @dataProvider getConfigurationDefaults
   */
  public function testConfigurationDefaults($convert_path, $expected) {
    $fc = \FileConverter\FileConverter::factory(FALSE);
    $engines = $fc->getEngines($convert_path, NULL, FALSE);
    $test = [];
    foreach ($engines as $engine) {
      $test[get_class($engine)] = $engine->getConfiguration();
    }

    // JSON-encode the arrays so that sort order is tested as well.
    $this->assertEquals(json_encode($test), json_encode($expected));
  }

  /**
   * Names a Linux distribution and release from /etc/os-release.
   */
  public function testLinuxReleaseFromOsRelease() {
    if (php_uname('s') !== 'Linux' || !is_readable('/etc/os-release')) {
      $this->markTestSkipped('Needs Linux with /etc/os-release.');
    }
    $release = parse_ini_file('/etc/os-release');
    $settings = \FileConverter\FileConverter::factory()->getSettings();
    $this->assertSame(ucfirst($release['ID'] ?? ''), $settings['operating_system']);
    $this->assertSame($release['VERSION_ID'] ?? '', $settings['operating_system_version']);
  }

  public static function getConfigurationDefaults() {
    return [
      [
        'pdf->jpg',
        [
          'FileConverter\Engine\Convert\ImageMagick' => [
            '#engine' => 'Convert\\ImageMagick',
            "colorspace" => "sRGB",
            "flatten" => 1,
            "define" => 'pdf:use-cropbox=true',
          ],
        ],
      ],
      [
        'rtf->pdf',
        [
          'FileConverter\Engine\Convert\LibreOffice' => [
            '#engine' => 'Convert\\LibreOffice',
          ],
          'FileConverter\Engine\Convert\Unoconv' => [
            '#engine' => 'Convert\\Unoconv',
          ],
          'FileConverter\Engine\Convert\AbiWord' => [
            '#engine' => 'Convert\\AbiWord',
          ],
          'FileConverter\Engine\Chain' => [
            '#engine' => 'Chain',
            'chain' => 'rtf->ps->pdf',
          ],
        ]
      ],
      [
        'docx->html',
        [
          'FileConverter\Engine\Convert\Pandoc' => [
            '#engine' => 'Convert\\Pandoc',
            'from' => 'docx',
            'to' => 'html5',
            'shift-heading-level-by' => 1,
          ],
        ],
      ],
    ];
  }

}