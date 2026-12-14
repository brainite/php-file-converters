<?php
/*
 * This file is part of the FileConverter package.
 *
 * (c) Greg Payne
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FileConverter\Engine\Convert;

use FileConverter\Engine\EngineBase;
use FileConverter\Util\Shell;
use FileConverter\Engine\Helper\Archive;
class ImageMagick extends EngineBase {
  // Group 1 options are settings, written before the source because they
  // decide how it is read (density, colorspace, a define) or written
  // (quality). Group 2 options are operators on the image read, written after
  // the source: run as `magick`, ImageMagick 7 refuses an operator such as
  // -resize, -alpha or -flatten before an image has been read.
  protected $cmd_options = array(
    array(
      'name' => 'density',
      'mode' => Shell::SHELL_ARG_BASIC_SGL,
      // Density is important when converting from PDF or vector
      //  System default: 72
      //  Higher density effectively increases the image size
      //  Higher density can combine with `-resize 50%` for "supersampling"
      'default' => NULL,
      'group' => 1,
    ),
    array(
      'name' => 'resize',
      'mode' => Shell::SHELL_ARG_BASIC_SGL,
      'default' => NULL,
      'group' => 2,
    ),
    array(
      'name' => 'colorspace',
      'mode' => Shell::SHELL_ARG_BASIC_SGL,
      'default' => NULL,
      'group' => 1,
    ),
    array(
      'name' => 'alpha',
      'mode' => Shell::SHELL_ARG_BASIC_SGL,
      'default' => NULL,
      'group' => 2,
    ),
    array(
      'name' => 'quality',
      'mode' => Shell::SHELL_ARG_BASIC_SGL,
      'default' => NULL,
      'group' => 1,
    ),
    array(
      'name' => 'flatten',
      'mode' => Shell::SHELL_ARG_BOOL_SGL,
      'default' => NULL,
      'group' => 2,
    ),
    array(
      'name' => 'define',
      'mode' => Shell::SHELL_ARG_BASIC_SGL,
      'default' => NULL,
      'group' => 1,
    ),
  );

  public function convertFile($source, $destination) {
    if (preg_match('@(?:zip|directory)/(?<ext>.*)$@s', $this->conversion[1], $arr)) {
      // Create a temp directory and convert the images.
      $ext = $arr['ext'];
      $imageArchive = new Archive($this);
      $imagePath = $imageArchive->getTempDirectory();
      $output = $this->shell(array(
        $this->cmd,
        Shell::argOptions($this->cmd_options, $this->configuration, 1),
        $this->getSourceArgument($source, FALSE),
        Shell::argOptions($this->cmd_options, $this->configuration, 2),
        "$imagePath/page.$ext",
      ));
      // An archive of no pages is a failed conversion, not an empty success.
      if (!is_file("$imagePath/page.$ext") && !is_file("$imagePath/page-0.$ext")) {
        throw new \ErrorException($output);
      }

      // Create the temp directory
      $archive = new Archive($this);
      $tmp = $archive->getTempDirectory();
      // Rename the multiple image files in a standardized way
      if (is_file("$imagePath/page.$ext")) {
        $path = "$tmp/page1.$ext";
        $this->isTempWritable($path);
        rename("$imagePath/page.$ext", $path);
      }
      else {
        $i = 0;
        while (is_file("$imagePath/page-$i.$ext")) {
          $path = "$tmp/page" . ($i + 1) . ".$ext";
          $this->isTempWritable($path);
          rename("$imagePath/page-$i.$ext", $path);
          ++$i;
        }
      }
      // Zip the files
      $archive->save($destination);
      return;
    }

    return parent::convertFile($source, $destination);
  }

  public function getConvertFileShell($source, &$destination) {
    $multipage = array(
      'pdf',
    );
    $first_page = in_array($this->conversion[0], $multipage)
      && !in_array($this->conversion[1], $multipage);
    return array(
      $this->cmd,
      Shell::argOptions($this->cmd_options, $this->configuration, 1),
      $this->getSourceArgument($source, $first_page),
      Shell::argOptions($this->cmd_options, $this->configuration, 2),
      $destination,
    );
  }

  /**
   * Names the source for ImageMagick.
   *
   * A local PDF source is read through the PDF coder by name, so a file
   * Ghostscript cannot read is refused instead of being read by whichever
   * coder its first bytes suggest (an SVG or an image given a .pdf name).
   * Ghostscript also reads PostScript, so the coder does not prove that the
   * file is a PDF. A web source keeps its URL, which the PDF coder cannot
   * fetch.
   *
   * @param string $source
   *   The path of the source file.
   * @param bool $first_page
   *   Whether to read only the first page.
   *
   * @return string
   *   The source argument.
   */
  protected function getSourceArgument($source, $first_page) {
    if ($this->conversion[0] === 'pdf' && !preg_match('@^https?://@', $source)) {
      $source = "pdf:$source";
    }
    if ($first_page) {
      $source .= '[0]';
    }
    return $source;
  }

  /**
   * {@inheritdoc}
   *
   * ImageMagick can exit with an error yet leave an empty file behind, and
   * can exit with an error on a PDF it still renders, so the output alone
   * decides: a destination file with nothing in it is a failure.
   */
  protected function isConverted($path) {
    clearstatcache(TRUE, $path);
    return is_file($path) && filesize($path) > 0;
  }

  protected function getHelpInstallation($os, $os_version) {
    $help = array(
      'title' => 'ImageMagick',
      'url' => 'http://www.imagemagick.org/',
    );
    switch ($os) {
      case 'Ubuntu':
        $help['os'] = 'confirmed on Ubuntu 12.04';
        $help['apt-get'] = 'imagemagick';
        return $help;
    }

    return parent::getHelpInstallation($os, $os_version);
  }

  public function isAvailable() {
    $this->cmd = $this->shellWhich('convert');
    return isset($this->cmd);
  }
}