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
   * Names a Linux distribution and release from an os-release file.
   *
   * @dataProvider getOsReleaseFiles
   */
  public function testReadOsRelease($contents, $expected) {
    $path = tempnam(sys_get_temp_dir(), 'os-release-');
    file_put_contents($path, $contents);
    try {
      $this->assertSame($expected, \FileConverter\Configuration\ConfigurationDefaults::readOsRelease($path));
    }
    finally {
      unlink($path);
    }
  }

  /**
   * Leaves both values empty, without a warning, where the file is missing.
   */
  public function testReadOsReleaseMissingFile() {
    $path = sys_get_temp_dir() . '/os-release-missing-' . uniqid();
    $this->assertSame([
      'operating_system' => '',
      'operating_system_version' => '',
    ], \FileConverter\Configuration\ConfigurationDefaults::readOsRelease($path));
  }

  public static function getOsReleaseFiles() {
    $expect = function ($os, $version) {
      return ['operating_system' => $os, 'operating_system_version' => $version];
    };
    return [
      'double-quoted' => [
        "PRETTY_NAME=\"Ubuntu 24.04 LTS\"\nNAME=\"Ubuntu\"\nVERSION_ID=\"24.04\"\nID=ubuntu\nID_LIKE=debian\n",
        $expect('Ubuntu', '24.04'),
      ],
      'name differs from id' => [
        "NAME=\"Debian GNU/Linux\"\nVERSION_ID=\"13\"\nID=debian\n",
        $expect('Debian', '13'),
      ],
      'single-quoted' => [
        "ID='fedora'\nVERSION_ID='41'\n",
        $expect('Fedora', '41'),
      ],
      'unquoted shell characters elsewhere' => [
        "ID=example\nVERSION_ID=2.1\nVARIANT=Server Edition (x)\nEXTRA=a!b&c\n",
        $expect('Example', '2.1'),
      ],
      'no id or version' => [
        "NAME=\"Example Linux\"\n",
        $expect('', ''),
      ],
      'unparsable' => [
        "ID=example\nVERSION_ID=1\nNONE=x\n",
        $expect('', ''),
      ],
    ];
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
            'timeout' => 120,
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