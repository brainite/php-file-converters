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
  protected $cmd_options = [
    [
      'name' => 'density',
      'mode' => Shell::SHELL_ARG_BASIC_SGL,
      // Density is important when converting from PDF or vector
      //  System default: 72
      //  Higher density effectively increases the image size
      //  Higher density can combine with `-resize 50%` for "supersampling"
      'default' => NULL,
      'group' => 1,
    ],
    [
      'name' => 'resize',
      'mode' => Shell::SHELL_ARG_BASIC_SGL,
      'default' => NULL,
      'group' => 2,
    ],
    [
      'name' => 'colorspace',
      'mode' => Shell::SHELL_ARG_BASIC_SGL,
      'default' => NULL,
      'group' => 1,
    ],
    [
      'name' => 'alpha',
      'mode' => Shell::SHELL_ARG_BASIC_SGL,
      'default' => NULL,
      'group' => 2,
    ],
    [
      'name' => 'quality',
      'mode' => Shell::SHELL_ARG_BASIC_SGL,
      'default' => NULL,
      'group' => 1,
    ],
    [
      'name' => 'flatten',
      'mode' => Shell::SHELL_ARG_BOOL_SGL,
      'default' => NULL,
      'group' => 2,
    ],
    [
      'name' => 'define',
      'mode' => Shell::SHELL_ARG_BASIC_SGL,
      'default' => NULL,
      'group' => 1,
    ],
  ];

  /**
   * Whether the last command ran until its time limit stopped it.
   *
   * @var bool
   */
  protected $timedOut = FALSE;

  public function convertFile($source, $destination) {
    // Refuse a mistyped limit before any temporary copy of the source exists.
    $this->getTimeout();
    if (preg_match('@(?:zip|directory)/(?<ext>.*)$@s', $this->conversion[1], $arr)) {
      // Create a temp directory and convert the images.
      $ext = $arr['ext'];
      $imageArchive = new Archive($this);
      $imagePath = $imageArchive->getTempDirectory();
      $output = $this->shell([
        $this->cmd,
        Shell::argOptions($this->cmd_options, $this->configuration, 1),
        $this->getSourceArgument($source, FALSE),
        Shell::argOptions($this->cmd_options, $this->configuration, 2),
        "$imagePath/page.$ext",
      ]);
      // An archive of no pages, or of the pages written before the time limit
      // stopped the command, is a failed conversion, not an empty success.
      if ($this->timedOut || (!is_file("$imagePath/page.$ext") && !is_file("$imagePath/page-0.$ext"))) {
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
    $multipage = [
      'pdf',
    ];
    $first_page = in_array($this->conversion[0], $multipage)
      && !in_array($this->conversion[1], $multipage);
    return [
      $this->cmd,
      Shell::argOptions($this->cmd_options, $this->configuration, 1),
      $this->getSourceArgument($source, $first_page),
      Shell::argOptions($this->cmd_options, $this->configuration, 2),
      $destination,
    ];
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
   * decides: a destination file with nothing in it is a failure. So is any
   * output of a command the time limit stopped, which may be partial.
   */
  protected function isConverted($path) {
    clearstatcache(TRUE, $path);
    return !$this->timedOut && is_file($path) && filesize($path) > 0;
  }

  /**
   * {@inheritdoc}
   *
   * With a 'timeout' in the configuration, in seconds, the engine's own
   * ImageMagick command runs under coreutils `timeout` and is killed 10
   * seconds after it is asked to stop, so a file Ghostscript hangs on cannot
   * hold the caller indefinitely. A command that runs for the whole limit
   * counts as stopped, since shell_exec() gives no exit status, and any
   * temporary file ImageMagick had open is left in its temporary directory.
   * Other commands that come through here, such as shellWhich()'s lookups
   * and an archive's `cd` and `zip`, run as they are. Where `timeout` is not
   * installed, or on Windows, whose `timeout` command only waits, the command
   * runs without a limit, as it does with any other `timeout`, such as
   * BusyBox's, which stops only the command it starts and not the Ghostscript
   * that ImageMagick runs, so it would not free the caller.
   *
   * @throws \ErrorException
   *   When 'timeout' is not a number of seconds.
   */
  public function shell($command) {
    if (!is_array($command) || !isset($this->cmd) || reset($command) !== $this->cmd) {
      return parent::shell($command);
    }

    $this->timedOut = FALSE;
    $seconds = $this->getTimeout();
    $timeout = NULL;
    if (isset($seconds) && PHP_OS_FAMILY !== 'Windows') {
      $timeout = $this->getCoreutilsTimeout();
    }
    if (!isset($timeout)) {
      return parent::shell($command);
    }

    $start = hrtime(TRUE);
    $output = parent::shell(array_merge([$timeout, '-k', '10', (string) $seconds], $command));
    if ((hrtime(TRUE) - $start) / 1e9 >= $seconds) {
      $this->timedOut = TRUE;
      $output = trim("ImageMagick did not finish within $seconds seconds and was stopped.\n$output");
    }
    return $output;
  }

  /**
   * Returns the path of a coreutils `timeout`, or NULL where there is none.
   *
   * GNU coreutils `timeout` runs its command in a process group of its own
   * and signals the whole group, Ghostscript included. The answer for each
   * path is kept for the process.
   *
   * @return string|null
   *   The path, or NULL where `timeout` is missing or is not GNU coreutils.
   */
  protected function getCoreutilsTimeout() {
    static $coreutils = [];
    $path = $this->shellWhich('timeout');
    if (!isset($path)) {
      return NULL;
    }
    if (!array_key_exists($path, $coreutils)) {
      $version = $this->shell([$path, '--version']);
      $coreutils[$path] = str_contains($version, 'GNU coreutils');
    }
    return $coreutils[$path] ? $path : NULL;
  }

  /**
   * Returns the configured time limit.
   *
   * @return int|float|null
   *   The limit in seconds, or NULL for none: 'timeout' unset, empty, FALSE
   *   or 0.
   *
   * @throws \ErrorException
   *   When 'timeout' is not a number of seconds, such as '2m' or -1, so a
   *   mistyped limit is not silently dropped.
   */
  protected function getTimeout() {
    $seconds = $this->configuration['timeout'] ?? NULL;
    if (is_string($seconds)) {
      $seconds = trim($seconds);
    }
    if ($seconds === NULL || $seconds === FALSE || $seconds === '') {
      return NULL;
    }
    if (!is_numeric($seconds) || $seconds < 0) {
      throw new \ErrorException("The ImageMagick 'timeout' setting must be a number of seconds.");
    }
    return $seconds == 0 ? NULL : $seconds + 0;
  }

  protected function getHelpInstallation($os, $os_version) {
    $help = [
      'title' => 'ImageMagick',
      'url' => 'http://www.imagemagick.org/',
    ];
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