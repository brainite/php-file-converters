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
   * Whether the last limited command was stopped by a signal.
   *
   * Set when its time limit stopped it, and when it was killed from
   * elsewhere, such as by the out-of-memory killer; either way, what it
   * wrote may be partial.
   *
   * @var bool
   */
  protected $stopped = FALSE;

  /**
   * Prefixes the exit status of `timeout`, printed after a limited command.
   */
  const EXIT_MARKER = '[fileconverter timeout exit status ';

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
      // An archive of no pages, or of the pages written before the command
      // was stopped, is a failed conversion, not an empty success.
      if ($this->stopped || (!is_file("$imagePath/page.$ext") && !is_file("$imagePath/page-0.$ext"))) {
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
   * output of a command that was stopped, which may be partial.
   */
  protected function isConverted($path) {
    clearstatcache(TRUE, $path);
    return !$this->stopped && is_file($path) && filesize($path) > 0;
  }

  /**
   * {@inheritdoc}
   *
   * With a 'timeout' in the configuration, in seconds, the engine's own
   * ImageMagick command runs under coreutils `timeout` and is killed 10
   * seconds after it is asked to stop, so a file Ghostscript hangs on cannot
   * hold the caller indefinitely. `timeout`'s exit status, printed after the
   * command, says whether it stopped the command; a stopped command leaves
   * any temporary file ImageMagick had open in ImageMagick's temporary
   * directory. Other commands that come through here, such as shellWhich()'s
   * lookups and an archive's `cd` and `zip`, run as they are. Without a
   * coreutils `timeout` (see getCoreutilsTimeout()), or on Windows, whose
   * `timeout` command only waits, the command runs without a limit, and the
   * converter's log says so.
   *
   * @throws \ErrorException
   *   When 'timeout' is not a number of seconds.
   */
  public function shell($command) {
    if (!is_array($command) || !isset($this->cmd) || reset($command) !== $this->cmd) {
      return parent::shell($command);
    }

    $this->stopped = FALSE;
    $seconds = $this->getTimeout();
    if (!isset($seconds)) {
      return parent::shell($command);
    }
    $timeout = PHP_OS_FAMILY === 'Windows' ? NULL : $this->getCoreutilsTimeout();
    if (!isset($timeout)) {
      $this->converter->addLog('ImageMagick', "No coreutils timeout was found, so the command runs without its $seconds-second limit.");
      return parent::shell($command);
    }

    // Capture the command's own output, then print timeout's exit status:
    // 124 when it stopped the command, 137 when the command was killed.
    $start = hrtime(TRUE);
    $output = parent::shell(array_merge(
      [$timeout, '-k', '10', (string) $seconds],
      $command,
      [Shell::arg('2>&1; echo "' . self::EXIT_MARKER . '$?"', Shell::SHELL_SAFE)]
    ));
    $status = NULL;
    if (preg_match('@' . preg_quote(self::EXIT_MARKER, '@') . '(\d+)\s*$@', $output, $match, PREG_OFFSET_CAPTURE)) {
      $status = (int) $match[1][0];
      $output = trim(substr($output, 0, $match[0][1]));
    }
    // 124 is the limit stopping the command, and a status above 128 a
    // signal. A kill is the limit's where the limit had passed; before it,
    // the kill came from elsewhere, such as the out-of-memory killer. Either
    // way the command was stopped, and what it wrote may be partial.
    $elapsed = (hrtime(TRUE) - $start) / 1e9;
    if ($status === 124 || ($status > 128 && $elapsed >= $seconds)) {
      $this->stopped = TRUE;
      $output = trim("ImageMagick did not finish within $seconds seconds and was stopped.\n$output");
    }
    elseif ($status > 128) {
      $this->stopped = TRUE;
      $output = trim("ImageMagick was killed by signal " . ($status - 128) . " before its $seconds-second limit.\n$output");
    }
    return $output;
  }

  /**
   * Returns the path of a coreutils `timeout`, or NULL where there is none.
   *
   * GNU's and uutils' coreutils `timeout` run their command in a process
   * group of their own and signal the whole group, so the Ghostscript that
   * ImageMagick runs stops with it. BusyBox's signals only the command it
   * starts, which would leave a hung Ghostscript holding the caller, so it
   * is not used. The answer for each path is kept for the process.
   *
   * @return string|null
   *   The path, or NULL where `timeout` is missing or is not coreutils.
   */
  protected function getCoreutilsTimeout() {
    static $coreutils = [];
    $path = $this->shellWhich('timeout');
    if (!isset($path)) {
      return NULL;
    }
    if (!array_key_exists($path, $coreutils)) {
      $version = $this->shell([$path, '--version']);
      $coreutils[$path] = (bool) preg_match('@\(\S*\s*coreutils\)@', $version);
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