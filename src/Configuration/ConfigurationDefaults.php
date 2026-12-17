<?php
/*
 * This file is part of the FileConverter package.
 *
 * (c) Greg Payne
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FileConverter\Configuration;

class ConfigurationDefaults extends ConfigurationBase {
  public function getAllConverters() {
    return $this->converters;
  }

  /**
   * Names a Linux distribution and its release from an os-release file.
   *
   * @param string $path
   *   The os-release file to read, normally /etc/os-release.
   *
   * @return array
   *   'operating_system' is the file's ID, capitalized as engines match it
   *   ('Ubuntu', 'Debian'), and 'operating_system_version' its VERSION_ID.
   *   Each is empty where the file is missing, cannot be read or parsed, or
   *   does not name it.
   */
  public static function readOsRelease($path) {
    // Raw mode reads shell-style values that the normal INI grammar rejects,
    // such as an unquoted parenthesis, and leaves them unconverted. A file
    // that still cannot be read or parsed yields empty values, not a warning.
    $release = @parse_ini_file($path, FALSE, INI_SCANNER_RAW) ?: [];
    $value = function ($key) use ($release) {
      // Raw mode strips double quotes but keeps single quotes.
      return preg_replace("@^'(.*)'$@s", '$1', trim((string) ($release[$key] ?? '')));
    };
    return [
      'operating_system' => ucfirst($value('ID')),
      'operating_system_version' => $value('VERSION_ID'),
    ];
  }

  public function __construct(&$settings) {
    $settings = array_replace([
      'temp_dir' => sys_get_temp_dir() . '/fileconverter',
      'operating_system' => php_uname('s'),
      'operating_system_version' => php_uname('r'),
      // Override the default $PATH environmental variable.
      'env_path' => NULL,
    ], (array) $settings);
    if (!is_dir($settings['temp_dir'])) {
      @mkdir($settings['temp_dir'], 0755, TRUE);
    }

    // Attempt to get better OS information.
    if ($settings['operating_system'] === 'Linux') {
      $settings = array_replace($settings, self::readOsRelease('/etc/os-release'));
    }
    elseif ($settings['operating_system'] === 'Windows NT') {
      // Differentiate based on 32/64-bit but NOT based on build number.
      if (preg_match('@^build (\d+) \((Windows [^ ]+ )(.*?)\)$@', php_uname('v'), $arr)) {
        $settings['operating_system'] = preg_replace('@\s@s', '', $arr[2]);
        $settings['operating_system_version'] = preg_replace('@\s@s', '', $arr[3]
          . php_uname('m'));
        $settings['operating_system_version'] = strtr($settings['operating_system_version'], [
          'Edition' => '',
          'ServicePack' => 'SP',
        ]);
      }
    }

    // Configure default converter paths.
    // This does NOT mean that the converters are available.
    $this->converters = [
      'doc->txt' => [
        'catdoc:default' => [
          '#engine' => 'Convert\\Catdoc',
        ],
      ],
      'html->eml' => [
        'nativearchive:default' => [
          '#engine' => 'Convert\\NativeArchive',
        ],
      ],
      'msg->eml' => [
        'msgconvert:default' => [
          '#engine' => 'Convert\\MsgConvert',
        ],
      ],
      'html->pdf' => [
        'htmldoc:default' => [
          '#engine' => 'Convert\\Htmldoc',
        ],
        'wkhtmltopdf:default' => [
          '#engine' => 'Convert\\WkHtmlToPdf',
        ],
        'weasyprint:default' => [
          '#engine' => 'Convert\\WeasyPrint',
        ],
        'xhtml2pdf:default' => [
          '#engine' => 'Convert\\Xhtml2Pdf',
        ],
        'mpdf:default' => [
          '#engine' => 'Convert\\Mpdf',
        ],
        'html->ps->pdf' => [
          '#engine' => 'Chain',
          'chain' => 'html->ps->pdf',
        ],
      ],
      'html->(pdf|jpg)' => [
        'phantomjs:default' => [
          '#engine' => 'Convert\\PhantomJs',
        ],
      ],
      'wiki->html' => [
        'wikiwym:default' => [
          '#engine' => 'Convert\\Wikiwym',
          'code-block-lang' => 'php',
        ],
      ],
      'wiki->md' => [
        'googlecode->github' => [
          '#engine' => 'Chain',
          'chain' => 'wiki->html->md',
        ],
      ],
      '(html|markdown|textile|rst|docbook|latex)->(pdf|markdown|html|latex|context|mediawiki|textile|org|texinfo|docbook|docx|epub|mobi|asciidoc|rtf)' => [
        'docverter:default' => [
          '#engine' => 'Convert\\Docverter',
        ],
      ],
      '(html|txt|md|rst|dbk|textile|opml|tex|wiki)->(pdf|html|docx|odt|dbk|md|txt|opml|rtf|epub|epub3|fb2|man)' => [
        'pandoc:default' => [
          '#engine' => 'Convert\\Pandoc',
        ],
      ],
      'docx->html' => [
        'pandoc:default' => [
          '#engine' => 'Convert\\Pandoc',
          'from' => 'docx',
          'to' => 'html5',
          // Word's Heading 1 becomes <h2>, leaving <h1> to the page title.
          'shift-heading-level-by' => 1,
        ],
      ],
      '(jpg|png|gif|svg|tiff|wmf)->(jpg|png|gif|svg|tiff|wmf)' => [
        'imagemagick:default' => [
          '#engine' => 'Convert\\ImageMagick',
        ],
      ],
      'pdf->(jpg|png)' => [
        'imagemagick:default' => [
          '#engine' => 'Convert\\ImageMagick',
          "colorspace" => "sRGB",
          "flatten" => 1,
          "define" => 'pdf:use-cropbox=true',
          // Seconds before a render Ghostscript hangs on is stopped. The
          // routes to every page set none, since a long PDF can take any time;
          // a caller sets one there.
          'timeout' => 120,
        ],
      ],
      'pdf->(zip/jpg|directory/jpg)' => [
        'imagemagick:default' => [
          '#engine' => 'Convert\\ImageMagick',
          "colorspace" => "sRGB",
          // Double-resolution output
          'density' => '144',
        ],
      ],
      'pdf->(zip/png|directory/png)' => [
        'imagemagick:default' => [
          '#engine' => 'Convert\\ImageMagick',
          "colorspace" => "sRGB",
          // Supersampling with double-resolution output
          'density' => '288',
          'resize' => '50%',
        ],
      ],
      'ps->pdf' => [
        'ghostscript:default' => [
          '#engine' => 'Convert\\GhostScript',
        ],
      ],
      'pdf->pdf/grayscale' => [
        'pdfgrayscale:default' => [
          '#engine' => 'Convert\\PdfGrayscale',
        ],
      ],
      '(bib|doc|pdb|psw|rtf|ltx|sdw|sxw|txt|vor|html)->pdf' => [
        'libreoffice:default' => [
          '#engine' => 'Convert\\LibreOffice',
        ],
      ],
      '(ppt|pptx)->pdf' => [
        'libreoffice:default' => [
          '#engine' => 'Convert\\LibreOffice',
        ],
        'unoconv:default' => [
          '#engine' => 'Convert\\Unoconv',
        ],
      ],
      '(ppt|pptx)->(directory/jpg|zip/jpg)' => [
        'pptx->pdf->img' => [
          '#engine' => 'Chain',
          'chain' => 'pptx->pdf->*',
        ],
      ],
      'pptx->json' => [
        'nativemeta:default' => [
          '#engine' => 'Convert\\NativeMeta',
        ],
      ],
      'pptx->(directory/slideshow|zip/slideshow)' => [
        'nativeslideshow:schedule' => [
          '#engine' => 'Convert\\NativeSlideshow',
          'mode' => 'schedule',
          'captions' => FALSE,
        ],
      ],
      'rtf->pdf' => [
        'unoconv:default' => [
          '#engine' => 'Convert\\Unoconv',
        ],
        'abiword:default' => [
          '#engine' => 'Convert\\AbiWord',
        ],
        'rtf->ps->pdf' => [
          '#engine' => 'Chain',
          'chain' => 'rtf->ps->pdf',
        ],
      ],
      'webp->(jpg|gif|svg|tiff|wmf)' => [
        'webp->png->img' => [
          '#engine' => 'Chain',
          'chain' => 'webp->png->*',
        ],
      ],
      'webp->png' => [
        'webp:default' => [
          '#engine' => 'Convert\\WebP',
        ],
      ],
      '(jpg|gif|svg|tiff|wmf)->webp' => [
        'jpg->png->webp' => [
          '#engine' => 'Chain',
          'chain' => '*->png->webp',
        ],
      ],
      'png->webp' => [
        'webp:default' => [
          '#engine' => 'Convert\\WebP',
        ],
      ],
      'rtf->ps' => [
        'ted:default' => [
          '#engine' => 'Convert\\Ted',
        ],
        'unrtf:default' => [
          '#engine' => 'Convert\\Unrtf',
        ],
      ],
      'rtf~string' => [
        'native:default' => [
          '#engine' => 'ReplaceString\\ReplaceStringNative'
        ],
      ],
      'txt~string' => [
        'native:default' => [
          '#engine' => 'ReplaceString\\ReplaceStringNative'
        ],
      ],
      'html~optimize' => [
        'email:archive' => [
          "#engine" => "Optimize\\FcHtmlWord"
        ],
        'htmlawed:safe' => [
          "#engine" => "Optimize\\HtmLawed",
          'comment' => '0',
          'elements' => 'a, abbr, acronym, address, area, b, bdo, big, blockquote, br, caption, center, cite, code, col, colgroup, dd, del, dfn, dir, div, dl, dt, em, font, h1, h2, h3, h4, h5, h6, hr, i, img, ins, kbd, label, legend, li, map, ol, p, pre, q, s, samp, small, span, strike, strong, sub, sup, table, tbody, td, textarea, tfoot, th, thead, tr, tt, u, ul',
          'tidy' => 1,
        ],
      ],
      'jpg~optimize' => [
        'jpegoptim:default' => [
          '#engine' => 'Optimize\\JpegOptim',
          'quiet' => TRUE,
          'strip-all' => TRUE,
        ],
      ],
      'pdf~optimize' => [
        'pdftk:default' => [
          '#engine' => 'Optimize\\Pdftk',
        ],
      ],
    ];
    parent::__construct($settings);
  }

}
