<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Test;

use PHPUnit\Framework\TestCase;

/**
 * The Desk fonts ship with the plugin under the OFL (plan Task 20): every @font-face URL resolves
 * to a bundled file, each family carries its licence, and nothing loads from a font CDN.
 * Kills: a CSS url pointing at a missing file, a dropped OFL.txt, a Google Fonts link.
 */
final class BundledFontsTest extends TestCase
{
    private const ROOT = __DIR__.'/..';

    public function testEveryFontFaceUrlIsABundledFile(): void
    {
        $css = file_get_contents(self::ROOT.'/Assets/css/streetdeal.css');
        preg_match_all('/url\("\.\.\/fonts\/([^"]+)"\)/', $css, $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $path) {
            $this->assertFileExists(self::ROOT.'/Assets/fonts/'.$path);
        }
    }

    public function testEachFamilyShipsItsOflLicence(): void
    {
        foreach (['Silkscreen', 'PixelifySans', 'VT323'] as $family) {
            $licence = self::ROOT.'/Assets/fonts/'.$family.'/OFL.txt';
            $this->assertFileExists($licence);
            $this->assertStringContainsString('SIL Open Font License', file_get_contents($licence));
        }
    }

    public function testNoFontCdnIsReferenced(): void
    {
        $root = realpath(self::ROOT);
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $checked = 0;
        foreach ($it as $file) {
            if (!preg_match('/\.(php|css|js|mjs)$/', $file->getFilename()) || str_starts_with($file->getPathname(), $root.'/Test/')) {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression('/fonts\.(googleapis|gstatic)\.com/', file_get_contents($file->getPathname()), $file->getPathname());
            $checked++;
        }
        $this->assertGreaterThan(5, $checked);
    }
}
