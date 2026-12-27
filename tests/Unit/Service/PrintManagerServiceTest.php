<?php

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Configuration\Section\PrintConfiguration;
use Photobooth\Service\PrintManagerService;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\TestCase;

final class PrintManagerServiceTest extends TestCase
{
    public function testStartPageUnlockRequiresAValidPinAndLimitsFailedAttempts(): void
    {
        $oldRoot = PathUtility::$rootPathCache;
        $root = sys_get_temp_dir() . '/photobooth-unlock-' . bin2hex(random_bytes(6));
        mkdir($root . '/var/run', 0700, true);
        mkdir($root . '/data', 0700);
        PathUtility::$rootPathCache = $root . DIRECTORY_SEPARATOR;

        try {
            $manager = new PrintManagerService();
            $rentalPin = password_hash('0173', PASSWORD_DEFAULT);
            $adminPin = password_hash('2184', PASSWORD_DEFAULT);
            self::assertTrue($manager->lockPrint());

            self::assertTrue($manager->unlockPrintWithPin('', null, $adminPin));
            self::assertFalse($manager->isPrintLocked());
            self::assertTrue($manager->lockPrint());

            foreach (['', '5930'] as $pin) {
                try {
                    $manager->unlockPrintWithPin($pin, $rentalPin, $adminPin);
                    self::fail('Unlock should reject a missing or incorrect PIN.');
                } catch (\DomainException $e) {
                    self::assertSame(403, $e->getCode());
                    self::assertTrue($manager->isPrintLocked());
                }
            }

            foreach (['0173', '2184'] as $validPin) {
                self::assertTrue($manager->unlockPrintWithPin($validPin, $rentalPin, $adminPin));
                self::assertFalse($manager->isPrintLocked());
                self::assertTrue($manager->lockPrint());
            }

            for ($i = 1; $i < 10; $i++) {
                try {
                    $manager->unlockPrintWithPin('5930', '0173', '2184');
                    self::fail('Incorrect PIN should never unlock printing.');
                } catch (\DomainException $e) {
                    self::assertSame(403, $e->getCode());
                }
            }
            try {
                $manager->unlockPrintWithPin('0173', $rentalPin, $adminPin);
                self::fail('Unlock attempts should be limited.');
            } catch (\DomainException $e) {
                self::assertSame(429, $e->getCode());
                self::assertTrue($manager->isPrintLocked());
            }
        } finally {
            PathUtility::$rootPathCache = $oldRoot;
            foreach (glob($root . '/var/run/*') ?: [] as $file) {
                unlink($file);
            }
            foreach (glob($root . '/data/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($root . '/var/run');
            rmdir($root . '/var');
            rmdir($root . '/data');
            rmdir($root);
        }
    }

    public function testExistingCommandsAndDefaultSelectionRemainUnchanged(): void
    {
        $config = PrintConfiguration::getNode()->getNode(true)->finalize([]);
        $this->assertSame('', $config['printer']);
        foreach (['custom %s', 'custom --copies %d %s'] as $command) {
            $this->assertSame($command, PrintManagerService::getPrintCommand('', $command));
            $this->assertSame($command, PrintManagerService::getPrintCommand('DNP', $command));
        }
    }

    public function testSelectedPrinterReplacesOnlyItsPlaceholder(): void
    {
        $file = "/tmp/photo's test.jpg";
        $printers = ['Canon', 'DNP', 'Other Queue'];
        if (PHP_OS_FAMILY !== 'Windows') {
            $printers[] = "quote';&<%s>";
        }
        foreach ($printers as $printer) {
            $config = PrintConfiguration::getNode()->getNode(true)->finalize(['printer' => $printer]);
            $this->assertSame($printer, $config['printer']);
            $command = PrintManagerService::getPrintCommand($printer, 'lp -d {printer} -o landscape %s');
            $this->assertSame('lp -d ' . escapeshellarg($printer) . ' -o landscape ' . escapeshellarg($file), sprintf($command, escapeshellarg($file)));
            $command = PrintManagerService::getPrintCommand($printer, 'lp -d {printer} -o landscape -n %d %s');
            $this->assertSame('lp -d ' . escapeshellarg($printer) . ' -o landscape -n 3 ' . escapeshellarg($file), sprintf($command, 3, escapeshellarg($file)));
        }
    }

    public function testPlaceholderRequiresPrinterSelection(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PrintManagerService::getPrintCommand('', 'lp -d {printer} %s');
    }

    public function testWindowsPrintCommandRejectsNamesThatCannotBeQuotedWithoutDataLoss(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('PHP shell escaping differs on Windows.');
        }

        $this->expectException(\InvalidArgumentException::class);
        PrintManagerService::getPrintCommand('Printer %TEMP%', 'print %s {printer}');
    }

    public function testPrinterDiscoveryUsesInstalledQueuesAndHandlesFailure(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('CUPS discovery is Linux-only.');
        }

        $directory = sys_get_temp_dir() . '/photobooth-lpstat-' . bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        $path = getenv('PATH');
        try {
            file_put_contents($directory . '/lpstat', "#!/bin/sh\nprintf '%s\\n' 'printer DNP is idle.' 'printer Canon disabled since today' 'printer 123 is idle.'\n");
            chmod($directory . '/lpstat', 0700);
            putenv('PATH=' . $directory);
            $this->assertSame(['DNP' => 'DNP', 'Canon' => 'Canon', 123 => '123'], PrintManagerService::getPrinters());
            file_put_contents($directory . '/lpstat', "#!/bin/sh\nexit 1\n");
            $this->assertSame([], PrintManagerService::getPrinters());
        } finally {
            putenv($path === false ? 'PATH' : 'PATH=' . $path);
            unlink($directory . '/lpstat');
            rmdir($directory);
        }
    }

    public function testCupsPrinterNameValidation(): void
    {
        self::assertTrue(PrintManagerService::isValidCupsPrinterName('DNP_DS620'));
        self::assertTrue(PrintManagerService::isValidCupsPrinterName('HP-LaserJet.1'));
        self::assertFalse(PrintManagerService::isValidCupsPrinterName(''));
        self::assertFalse(PrintManagerService::isValidCupsPrinterName('-bad'));
        self::assertFalse(PrintManagerService::isValidCupsPrinterName('bad;rm'));
        self::assertFalse(PrintManagerService::isValidCupsPrinterName('printer name'));
    }

    public function testParseCupsPrintersExtractsAllAndDisabledQueues(): void
    {
        $lines = [
            'printer DNP_DS620 is idle.  enabled since Mon Jan 01 10:00:00 2026',
            'printer Canon_CP1500 disabled since Mon Jan 01 10:05:00 2026 -',
            '        Paused',
            '',
            'printer Canon_CP1500 disabled since Mon Jan 01 10:05:00 2026',
            'printer -invalid disabled since today',
        ];

        $parsed = PrintManagerService::parseCupsPrinters($lines);
        self::assertSame(['DNP_DS620', 'Canon_CP1500'], $parsed['all']);
        self::assertSame(['Canon_CP1500'], $parsed['disabled']);
    }

    public function testParseCupsPrintersPreservesTrailingDotAndHyphen(): void
    {
        $lines = [
            'printer label-1. is idle.  enabled since Mon Jan 01 10:00:00 2026',
            'printer thermal-2- disabled since Mon Jan 01 10:05:00 2026',
        ];

        $parsed = PrintManagerService::parseCupsPrinters($lines);
        self::assertSame(['label-1.', 'thermal-2-'], $parsed['all']);
        self::assertSame(['thermal-2-'], $parsed['disabled']);
    }

    public function testSelectCupsPrintersToEnableFollowsOptionA(): void
    {
        $all = ['DNP_DS620', 'Canon_CP1500', 'PDF'];
        $disabled = ['Canon_CP1500', 'PDF'];

        // Configured printer exists -> target only it even if currently idle.
        self::assertSame(['DNP_DS620'], PrintManagerService::selectCupsPrintersToEnable($all, $disabled, 'DNP_DS620'));
        self::assertSame(['Canon_CP1500'], PrintManagerService::selectCupsPrintersToEnable($all, $disabled, ' Canon_CP1500 '));

        // Empty or unknown configured printer -> fallback to all disabled queues.
        self::assertSame(['Canon_CP1500', 'PDF'], PrintManagerService::selectCupsPrintersToEnable($all, $disabled, ''));
        self::assertSame(['Canon_CP1500', 'PDF'], PrintManagerService::selectCupsPrintersToEnable($all, $disabled, 'Missing_Printer'));

        // Nothing disabled and no configured printer -> empty list.
        self::assertSame([], PrintManagerService::selectCupsPrintersToEnable($all, [], ''));
    }
}
