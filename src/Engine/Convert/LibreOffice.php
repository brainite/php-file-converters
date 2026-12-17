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

/**
 * Converts documents with LibreOffice in headless mode.
 *
 * Each conversion runs in a LibreOffice user profile of its own, copied from a
 * template profile built once per temp_dir, so conversions started at the
 * same time on one host do not share, lock or overwrite one profile. HOME
 * stays the shared temp_dir, a writable home for the font cache LibreOffice
 * would otherwise rebuild on every run; the profile is not read from it.
 */
class LibreOffice extends EngineBase {
  protected $cmd_source_safe = FALSE;

  /**
   * The profile directories created for the conversion now running.
   *
   * @var string[]
   */
  protected $profiles = array();

  /**
   * Converts a file, then removes the profile the conversion ran in.
   *
   * The profile is removed whether or not the conversion succeeded.
   */
  public function convertFile($source, $destination) {
    try {
      return parent::convertFile($source, $destination);
    }
    finally {
      $this->removeProfiles();
    }
  }

  /**
   * Builds the conversion command, run in a profile of the conversion's own.
   *
   * Creates the profile directory and records it, so convertFile() removes it
   * once the command has run. A caller that runs the command some other way
   * removes it with removeProfiles().
   */
  public function getConvertFileShell($source, &$destination) {
    // Build the --convert-to value, appending an explicit filter name when the
    // 'convert-to' configuration key is set (e.g. 'convert-to' => 'MS Word 2007 XML').
    $convertTo = $this->conversion[1];
    if (!empty($this->configuration['convert-to'])) {
      $convertTo .= ':' . $this->configuration['convert-to'];
    }

    // Copy the template profile into a directory used by this conversion only.
    $this->removeStaleProfiles();
    $template = $this->getTemplateProfile($convertTo);
    $profile = $this->createProfileDirectory('libreoffice-profile-');
    $this->profiles[] = $profile;
    if (isset($template)) {
      $this->copyDirectory($template, $profile);
    }

    // Build the conversion command. Each source is a uniquely named temporary
    // file, so conversions can share the output directory.
    $destination = str_replace('.' . $this->conversion[0], '.'
      . $this->conversion[1], $source);
    return array(
      $this->getHomeArgument(),
      $this->cmd,
      $this->getProfileArgument($profile),
      '--headless',
      '--convert-to',
      $convertTo,
      '--outdir',
      $this->settings['temp_dir'],
      $source
    );
  }

  /**
   * Returns the template profile, building it on the first run in temp_dir.
   *
   * LibreOffice initialises a new profile on its first run, which is slow.
   * The template is that initialised profile, built once by a throwaway
   * conversion. Two processes that build it at once each build their own and
   * move it into place; the first to arrive wins and the other discards its
   * copy.
   *
   * @param string $convertTo
   *   The --convert-to value of the conversion being prepared.
   *
   * @return string|null
   *   The template directory, or NULL when LibreOffice did not initialise a
   *   profile.
   */
  protected function getTemplateProfile($convertTo) {
    $template = $this->settings['temp_dir'] . '/libreoffice-template';
    if (is_dir($template)) {
      return $template;
    }

    // Run a basic conversion to initialise a profile.
    $build = $this->createProfileDirectory('libreoffice-template-');
    $tmp = $this->getTempFile('txt');
    file_put_contents($tmp, "Init LibreOffice configs");
    $this->shell(array(
      $this->getHomeArgument(),
      $this->cmd,
      $this->getProfileArgument($build),
      '--headless',
      '--convert-to',
      $convertTo,
      '--outdir',
      $this->settings['temp_dir'],
      $tmp
    ));
    @unlink($tmp);
    @unlink(str_replace('.txt', "." . $this->conversion[1], $tmp));

    // Move the profile into place, unless another process got there first.
    if (is_dir($build . '/user') && !is_dir($template) && @rename($build, $template)) {
      return $template;
    }
    $this->removeDirectory($build);
    return is_dir($template) ? $template : NULL;
  }

  /**
   * Creates an empty directory with a unique name in temp_dir.
   *
   * @param string $prefix
   *   The start of the directory name.
   *
   * @return string
   *   The path of the new directory.
   */
  protected function createProfileDirectory($prefix) {
    $attempts = 0;
    do {
      if (++$attempts > 10) {
        throw new \ErrorException("Unable to create a profile directory in '{$this->settings['temp_dir']}'");
      }
      $dir = $this->settings['temp_dir'] . '/' . $prefix . bin2hex(random_bytes(8));
    } while (!@mkdir($dir, 0700));
    return $dir;
  }

  /**
   * Returns the shell prefix that gives LibreOffice a writable home.
   *
   * Font and desktop caches are kept under HOME, which a web server's user
   * may not be able to write. They are safe to share between conversions.
   *
   * @return \FileConverter\Util\Shell
   *   The `export HOME=<temp_dir>;` prefix.
   */
  protected function getHomeArgument() {
    return Shell::arg('export HOME=' . escapeshellarg($this->settings['temp_dir']) . ';', Shell::SHELL_SAFE);
  }

  /**
   * Returns the argument that points LibreOffice at a profile directory.
   *
   * @param string $dir
   *   The absolute path of the profile directory.
   *
   * @return string
   *   The -env:UserInstallation argument, with the path as a file URL.
   */
  protected function getProfileArgument($dir) {
    $dir = realpath($dir) ?: $dir;
    $path = implode('/', array_map('rawurlencode', explode('/', $dir)));
    return '-env:UserInstallation=file://' . $path;
  }

  /**
   * Copies a directory and everything in it.
   *
   * @param string $source
   *   The directory to copy.
   * @param string $destination
   *   The directory to copy into, which must exist.
   */
  protected function copyDirectory($source, $destination) {
    foreach (scandir($source) as $name) {
      if ($name === '.' || $name === '..') {
        continue;
      }
      $from = $source . '/' . $name;
      $to = $destination . '/' . $name;
      if (is_link($from)) {
        symlink(readlink($from), $to);
      }
      elseif (is_dir($from)) {
        mkdir($to, 0700);
        $this->copyDirectory($from, $to);
      }
      else {
        copy($from, $to);
      }
    }
  }

  /**
   * Removes a directory and everything in it.
   *
   * @param string $dir
   *   The directory to remove.
   */
  protected function removeDirectory($dir) {
    if (is_link($dir) || !is_dir($dir)) {
      @unlink($dir);
      return;
    }
    // Another process may be removing the same stale directory.
    $names = @scandir($dir);
    if ($names === FALSE) {
      return;
    }
    foreach ($names as $name) {
      if ($name !== '.' && $name !== '..') {
        $this->removeDirectory($dir . '/' . $name);
      }
    }
    @rmdir($dir);
  }

  /**
   * Removes profile directories a killed or crashed process left behind.
   *
   * A conversion removes its own profile when it returns, but a process that
   * is killed while LibreOffice runs never does. A directory older than a day
   * belongs to no conversion still running.
   */
  protected function removeStaleProfiles() {
    // scandir() rather than glob(), which would read brackets or wildcards in
    // temp_dir as a pattern and match another directory.
    $stale = time() - 86400;
    $temp_dir = $this->settings['temp_dir'];
    foreach (@scandir($temp_dir) ?: array() as $name) {
      if (!preg_match('@^libreoffice-(profile|template)-@', $name)) {
        continue;
      }
      $dir = $temp_dir . '/' . $name;
      // A directory another user owns cannot be removed by this one.
      if (function_exists('posix_geteuid') && @fileowner($dir) !== posix_geteuid()) {
        continue;
      }
      if (is_dir($dir) && !is_link($dir) && @filemtime($dir) < $stale) {
        $this->removeDirectory($dir);
      }
    }
  }

  /**
   * Removes the profile directories recorded for the conversion.
   */
  public function removeProfiles() {
    foreach ($this->profiles as $profile) {
      $this->removeDirectory($profile);
    }
    $this->profiles = array();
  }

  protected function getHelpInstallation($os, $os_version) {
    $help = array(
      'title' => 'LibreOffice',
    );
    switch ($os) {
      case 'Ubuntu':
        $help['os'] = 'confirmed on Ubuntu 12.04';
        $help['apt-get'] = 'libreoffice';
        $help['notes'] = array(
          "/usr/bin/libreoffice is symlink to /usr/lib/libreoffice/program/soffice",
          "/usr/bin/soffice (competes with other apps) is symlink to /usr/lib/libreoffice/program/soffice",
        );
        return $help;
    }

    return parent::getHelpInstallation($os, $os_version);
  }

  public function getInfo() {
    $info = array(
      'title' => 'LibreOffice',
      'url' => 'http://www.libreoffice.org/',
      'profile' => array(
        'Ubuntu 12.04' => array(
          'os' => 'confirmed on Ubuntu 12.04',
          'apt-get' => 'libreoffice',
          'notes' => array(
            "/usr/bin/libreoffice is symlink to /usr/lib/libreoffice/program/soffice",
            "/usr/bin/soffice (competes with other apps) is symlink to /usr/lib/libreoffice/program/soffice",
          ),
        ),
      ),
      'version' => array(
        'LibreOffice' => NULL,
      ),
    );

    if ($this->isAvailable()) {
      $info['version'] = $this->getVersionInfo();
    }

    return $info;
  }

  public function getVersionInfo() {
    $info = array(
      'LibreOffice' => $this->shell($this->cmd . " --version")
    );
    $info["LibreOffice"] = preg_replace('@LibreOffice *@si', '', $info['LibreOffice']);
    return $info;
  }

  public function isAvailable() {
    $this->cmd = $this->shellWhich('libreoffice');
    return isset($this->cmd);
  }

}
