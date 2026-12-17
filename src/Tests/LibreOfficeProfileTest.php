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

use FileConverter\Engine\Convert\LibreOffice;
use FileConverter\FileConverter;
use FileConverter\Util\Shell;

/**
 * Run each LibreOffice conversion in a user profile of its own.
 *
 * The command test needs no binaries. The conversion tests are skipped when
 * LibreOffice is not installed. The temporary directory's name holds a space,
 * so the profile URL is exercised with one.
 */
class LibreOfficeProfileTest extends \PHPUnit\Framework\TestCase {
  protected $dir = NULL;

  protected function setUp(): void {
    $this->dir = sys_get_temp_dir() . '/fileconverter profile-' . uniqid();
    mkdir($this->dir, 0755, TRUE);
    // The engine resolves symlinks in temp_dir, as a macOS temp directory has.
    $this->dir = realpath($this->dir);
  }

  protected function tearDown(): void {
    if (isset($this->dir)) {
      self::remove($this->dir);
    }
  }

  /**
   * Two commands name two different profiles, neither of them under HOME.
   */
  public function testEachConversionNamesItsOwnProfile() {
    // A template already in place, so no initialising conversion runs.
    mkdir($this->dir . '/libreoffice-template/user', 0700, TRUE);
    file_put_contents($this->dir . '/libreoffice-template/user/bakery.txt', 'Rye loaves are ready at seven.');
    $engine = $this->engine();
    $this->setCommand($engine, '/usr/bin/soffice');

    $profiles = array();
    foreach (array('first', 'second') as $name) {
      $destination = NULL;
      $command = $this->render($engine->getConvertFileShell($this->dir . "/$name.txt", $destination));
      $this->assertStringContainsString('export HOME=' . escapeshellarg($this->dir) . ';', $command, 'HOME stays the shared temp_dir, for the font cache.');
      $this->assertSame(1, preg_match("@-env:UserInstallation=file://([^' ]+)@", $command, $match), $command);
      $profiles[] = rawurldecode($match[1]);
      $this->assertStringContainsString('%20', $match[1], 'The space in the path is encoded.');
    }

    $this->assertNotSame($profiles[0], $profiles[1]);
    foreach ($profiles as $profile) {
      $this->assertStringStartsWith($this->dir . '/libreoffice-profile-', $profile, 'The profile is not the one LibreOffice keeps under HOME.');
      $this->assertFileExists($profile . '/user/bakery.txt', 'The profile is a copy of the template.');
    }
  }

  /**
   * A conversion that fails still removes its profile.
   *
   * Needs no LibreOffice: the command is replaced by one that writes nothing,
   * which convertFile() reports as a failed conversion.
   */
  public function testFailedConversionRemovesItsProfile() {
    mkdir($this->dir . '/libreoffice-template/user', 0700, TRUE);
    $source = $this->dir . '/muffins.txt';
    file_put_contents($source, "Blueberry muffins, a dozen to a tray.\n");
    foreach (array('/bin/false', '/bin/true') as $command) {
      $engine = $this->engine();
      $this->setCommand($engine, $command);
      try {
        $engine->convertFile($source, $this->dir . '/muffins.pdf');
        $this->fail("$command wrote no PDF, so the conversion fails.");
      }
      catch (\ErrorException $e) {
        // Expected.
      }
      $this->assertSame(array(), glob($this->dir . '/libreoffice-profile-*') ?: array(), "The profile is removed after $command fails.");
    }
  }

  /**
   * A profile left by a killed process is removed once it is a day old.
   */
  public function testStaleProfilesAreRemoved() {
    mkdir($this->dir . '/libreoffice-template/user', 0700, TRUE);
    mkdir($this->dir . '/libreoffice-profile-stale', 0700);
    touch($this->dir . '/libreoffice-profile-stale', time() - 2 * 86400);
    mkdir($this->dir . '/libreoffice-profile-recent', 0700);
    $engine = $this->engine();
    $this->setCommand($engine, '/usr/bin/soffice');

    $destination = NULL;
    $engine->getConvertFileShell($this->dir . '/scones.txt', $destination);
    $engine->removeProfiles();

    $this->assertDirectoryDoesNotExist($this->dir . '/libreoffice-profile-stale');
    $this->assertDirectoryExists($this->dir . '/libreoffice-profile-recent', 'A profile that may still be in use is kept.');
  }

  /**
   * Conversions started at once in separate processes all write their PDF.
   *
   * Two processes sharing one profile collide only some of the time, so six
   * run together, which a shared profile fails nearly every run.
   */
  public function testConcurrentConversionsBothSucceed() {
    $this->engineOrSkip();
    $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
    $code = <<<'PHP'
require $argv[1];
$fc = \FileConverter\FileConverter::factory(FALSE);
$fc->setSetting('temp_dir', $argv[2]);
$engine = new \FileConverter\Engine\Convert\LibreOffice($fc, 'txt->pdf', $fc->getSettings(), array());
if (!$engine->isAvailable()) {
  exit(2);
}
$engine->convertFile($argv[3], $argv[4]);
PHP;

    $runs = array();
    foreach (array('bread', 'pastry', 'bagels', 'muffins', 'rolls', 'tarts') as $name) {
      $source = $this->dir . "/$name.txt";
      file_put_contents($source, "Fresh $name from the corner bakery, baked before dawn.\n");
      $log = $this->dir . "/$name.log";
      $process = proc_open(
        array(PHP_BINARY, '-r', $code, $autoload, $this->dir, $source, $this->dir . "/$name.pdf"),
        array(
          0 => array('file', '/dev/null', 'r'),
          1 => array('file', $log, 'w'),
          2 => array('file', $log, 'a'),
        ),
        $pipes
      );
      $this->assertIsResource($process);
      $runs[$name] = array($process, $log);
    }

    $deadline = time() + 120;
    foreach ($runs as $name => $run) {
      // proc_get_status() reports the exit code only on the first call after
      // the process ends, so that call's answer is the one kept.
      while (($info = proc_get_status($run[0]))['running'] && time() < $deadline) {
        usleep(100000);
      }
      if ($info['running']) {
        proc_terminate($run[0], 9);
        $this->fail("The $name conversion did not finish within two minutes.");
      }
      $status = $info['exitcode'];
      proc_close($run[0]);
      $this->assertSame(0, $status, "The $name conversion exited cleanly: " . file_get_contents($run[1]));
      $pdf = $this->dir . "/$name.pdf";
      $this->assertFileExists($pdf, "The $name conversion wrote its PDF.");
      $this->assertStringStartsWith('%PDF', file_get_contents($pdf));
    }
    $this->assertSame(array(), glob($this->dir . '/libreoffice-profile-*') ?: array(), 'Each profile is removed.');
  }

  /**
   * The template profile is built by the first conversion alone.
   */
  public function testTemplateIsInitialisedOnce() {
    $this->engineOrSkip();

    $counts = array();
    foreach (array('rolls', 'scones') as $name) {
      $source = $this->dir . "/$name.txt";
      file_put_contents($source, "A tray of $name cools by the window.\n");
      $engine = $this->engine(TRUE);
      $engine->isAvailable();
      $engine->convertFile($source, $this->dir . "/$name.pdf");
      $this->assertFileExists($this->dir . "/$name.pdf");
      $counts[] = count(array_filter($engine->commands, function ($command) {
        return strpos($command, '--convert-to') !== FALSE;
      }));
    }

    $this->assertSame(array(2, 1), $counts, 'The first conversion initialises the template and the second does not.');
    $this->assertDirectoryExists($this->dir . '/libreoffice-template/user');
    $this->assertSame(array(), glob($this->dir . '/libreoffice-profile-*') ?: array(), 'Each profile is removed.');
    $this->assertSame(array(), glob($this->dir . '/libreoffice-template-*') ?: array(), 'No template build is left behind.');
  }

  /**
   * Returns a txt->pdf LibreOffice engine whose temp_dir is the test's own.
   *
   * @param bool $recording
   *   TRUE for an engine that keeps each shell command it runs in $commands.
   */
  protected function engine($recording = FALSE) {
    $fc = FileConverter::factory(FALSE);
    $fc->setSetting('temp_dir', $this->dir);
    $settings = $fc->getSettings();
    if (!$recording) {
      return new LibreOffice($fc, 'txt->pdf', $settings, array());
    }
    return new class($fc, 'txt->pdf', $settings, array()) extends LibreOffice {
      public $commands = array();

      public function shell($command) {
        $words = array();
        foreach ((array) $command as $part) {
          $words[] = $part instanceof Shell ? $part->render() : $part;
        }
        $this->commands[] = implode(' ', $words);
        return parent::shell($command);
      }

    };
  }

  /**
   * Returns an engine that can run LibreOffice, or skips the test.
   */
  protected function engineOrSkip() {
    $engine = $this->engine();
    if (!$engine->isAvailable()) {
      $this->markTestSkipped('LibreOffice is not installed.');
    }
    return $engine;
  }

  /**
   * Sets the command an engine runs, as isAvailable() would.
   */
  protected function setCommand(LibreOffice $engine, $command) {
    $cmd = new \ReflectionProperty($engine, 'cmd');
    $cmd->setAccessible(TRUE);
    $cmd->setValue($engine, $command);
  }

  /**
   * Renders a command built of strings and Shell parts as the shell sees it.
   */
  protected function render(array $parts) {
    $words = array();
    foreach ($parts as $part) {
      $words[] = $part instanceof Shell ? $part->render() : escapeshellarg($part);
    }
    return implode(' ', $words);
  }

  /**
   * Removes a file or directory and everything in it.
   */
  protected static function remove($path) {
    if (is_link($path) || is_file($path)) {
      unlink($path);
      return;
    }
    if (!is_dir($path)) {
      return;
    }
    foreach (scandir($path) as $name) {
      if ($name !== '.' && $name !== '..') {
        self::remove($path . '/' . $name);
      }
    }
    rmdir($path);
  }

}
