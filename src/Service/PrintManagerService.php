<?php

namespace Photobooth\Service;

use Photobooth\Enum\FolderEnum;
use Photobooth\Environment;
use Photobooth\Utility\AdminKeypad;
use Photobooth\Utility\PathUtility;

class PrintManagerService
{
    /**
     * Path to the print database file.
     */
    public string $printDb = '';

    /**
     * Path to the print counter file.
     */
    public string $printCounter = '';

    /**
     * Path to the print lock file.
     */
    public string $printLockFile = '';

    public function __construct()
    {
        $this->printDb = FolderEnum::DATA->absolute() . DIRECTORY_SEPARATOR . 'printed.csv';
        $this->printCounter = FolderEnum::DATA->absolute() . DIRECTORY_SEPARATOR . 'print.count';
        $this->printLockFile = FolderEnum::DATA->absolute() . DIRECTORY_SEPARATOR . 'print.lock';
    }

    /**
     * Add a new entry to the print database.
     *
     * @param string $filename The filename associated with the print.
     * @param string $uniquename The unique name associated with the print.
     */
    public function addToPrintDb(string $filename, string $uniquename): bool
    {
        try {
            $csvData = [];
            $csvData[] = date('Y-m-d');
            $csvData[] = date('H:i:s');
            $csvData[] = $filename;
            $csvData[] = $uniquename;
            $handle = fopen($this->printDb, 'a');
            if (!$handle) {
                throw new \Exception('Failed to open print database.');
            }
            if (fputcsv($handle, $csvData, ',', '"', '\\') === false) {
                throw new \Exception('Failed to write to print database.');
            }
            fclose($handle);
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Get the total count of prints from the print database.
     */
    public function getPrintCountFromDB(): ?int
    {
        try {
            if (file_exists($this->printDb) && is_readable($this->printDb)) {
                $handle = fopen($this->printDb, 'r');
                if (!$handle) {
                    throw new \Exception('Failed to open print database.');
                }
                $linecount = 0;
                while (!feof($handle)) {
                    $line = (string) fgets($handle, 4096);
                    $linecount += substr_count($line, PHP_EOL);
                }
                fclose($handle);
                return $linecount;
            }
            return intval(0);
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Get the total count of prints from either the print counter file or the print database.
     */
    public function getPrintCountFromCounter(): ?int
    {
        try {
            if (file_exists($this->printCounter)) {
                $counterContent = file_get_contents($this->printCounter);
                if ($counterContent === false) {
                    throw new \Exception('Failed to read print counter.');
                }
                return (int) $counterContent;
            }
        } catch (\Exception $e) {
            // do nothing
        }

        return $this->getPrintCountFromDB();
    }

    /**
     * Check if printing is currently locked.
     */
    public function isPrintLocked(): bool
    {
        return file_exists($this->printLockFile);
    }

    /**
     * Lock the printing system.
     */
    public function lockPrint(): bool
    {
        try {
            $handle = fopen($this->printLockFile, 'w');
            if (!$handle) {
                throw new \Exception('Failed to lock print.');
            }
            fclose($handle);
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Unlock the printing system.
     */
    public function unlockPrint(): bool
    {
        try {
            if (file_exists($this->printLockFile) && unlink($this->printLockFile)) {
                return true;
            }
            throw new \Exception('Failed to unlock printing.');
        } catch (\Exception $e) {
            return false;
        }
    }

    public function unlockPrintWithPin(string $userPin, ?string $rentalPin, ?string $adminPin): bool
    {
        if (($rentalPin ?? '') === '') {
            return $this->unlockPrint();
        }
        if (!preg_match('/\A[0-9]{4}\z/', $userPin)) {
            throw new \DomainException('print_unlock_pin_invalid', 403);
        }

        $attemptsFile = @fopen(PathUtility::getAbsolutePath('var/run/print_unlock_attempts.json'), 'c+');
        if ($attemptsFile === false) {
            throw new \RuntimeException('Cannot open print unlock attempts.');
        }

        try {
            if (!flock($attemptsFile, LOCK_EX)) {
                throw new \RuntimeException('Cannot lock print unlock attempts.');
            }

            $now = time();
            $attempts = json_decode((string)stream_get_contents($attemptsFile), true);
            if (!is_array($attempts) || $now >= ($attempts['expires'] ?? 0)) {
                $attempts = ['count' => 0, 'expires' => $now + 300];
            }
            if ($attempts['count'] >= 10) {
                throw new \DomainException('print_unlock_pin_throttled', 429);
            }
            if (AdminKeypad::isValidPin($userPin, $rentalPin) || AdminKeypad::isValidPin($userPin, $adminPin)) {
                return $this->unlockPrint();
            }

            $attempts['count']++;
            $encoded = json_encode($attempts, JSON_THROW_ON_ERROR);
            if (!rewind($attemptsFile) || !ftruncate($attemptsFile, 0) || fwrite($attemptsFile, $encoded) !== strlen($encoded) || !fflush($attemptsFile)) {
                throw new \RuntimeException('Cannot save print unlock attempts.');
            }
            throw new \DomainException('print_unlock_pin_invalid', 403);
        } finally {
            fclose($attemptsFile);
        }
    }

    /**
     * Remove the print database file.
     */
    public function removePrintDb(): bool
    {
        try {
            if (file_exists($this->printDb) && unlink($this->printDb)) {
                return true;
            }
            throw new \Exception('Failed to remove print database.');
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Remove the print counter file.
     */
    public function removePrintCounter(): bool
    {
        try {
            if (file_exists($this->printCounter) && unlink($this->printCounter)) {
                return true;
            }
            throw new \Exception('Failed to remove print counter.');
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Reset the print system by removing the print database, unlocking print, and removing the print counter.
     */
    public function resetPrint(): void
    {
        try {
            $this->removePrintDb();
            $this->unlockPrint();
            $this->removePrintCounter();
        } catch (\Exception $e) {
            return;
        }
    }

    public static function getPrinters(bool $useCache = false): array
    {
        if (!function_exists('exec')) {
            return [];
        }

        $cacheDir = PathUtility::getAbsolutePath('var/cache');
        $cacheFile = $cacheDir . DIRECTORY_SEPARATOR . 'printers.json';
        if ($useCache && is_readable($cacheFile) && (time() - (int) @filemtime($cacheFile)) < 60) {
            $cached = json_decode((string) @file_get_contents($cacheFile), true);
            if (is_array($cached)) {
                return array_filter($cached, 'is_string');
            }
        }

        if (Environment::isWindows()) {
            exec('powershell.exe -NoProfile -NonInteractive -Command "[Console]::OutputEncoding = [System.Text.Encoding]::UTF8; ConvertTo-Json -InputObject @(Get-Printer -ErrorAction Stop | Select-Object -ExpandProperty Name) -Compress" 2>NUL', $output, $status);
            $names = $status === 0 ? json_decode(implode("\n", $output), true) : null;
            $names = is_array($names) ? array_filter($names, 'is_string') : [];
            $printers = array_combine($names, $names);
        } else {
            exec('LC_ALL=C lpstat -p 2>/dev/null', $output, $status);
            if ($status !== 0) {
                return [];
            }

            preg_match_all('/^printer (\S+) /m', implode("\n", $output), $matches);
            $printers = array_combine($matches[1], $matches[1]);
        }

        if ($useCache && (is_dir($cacheDir) || @mkdir($cacheDir, 0775, true))) {
            @file_put_contents($cacheFile, json_encode($printers), LOCK_EX);
        }

        return $printers;
    }

    public static function getPrintCommand(string $printer, string $command): string
    {
        if (!str_contains($command, '{printer}')) {
            return $command;
        }
        if ($printer === '') {
            throw new \InvalidArgumentException('Select a printer for the {printer} placeholder.');
        }
        if (Environment::isWindows() && strpbrk($printer, '"%!') !== false) {
            throw new \InvalidArgumentException('The Windows print command cannot safely pass a printer name containing ", % or !.');
        }

        // sprintf still processes the filename and copy placeholders afterwards.
        return str_replace('{printer}', str_replace('%', '%%', escapeshellarg($printer)), $command);
    }

    public static function getInstance(): self
    {
        if (!isset($GLOBALS[self::class])) {
            $GLOBALS[self::class] = new self();
        }

        return $GLOBALS[self::class];
    }
}
