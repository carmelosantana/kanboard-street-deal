<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Test;

use PHPUnit\Framework\TestCase;

/**
 * The seven city scenes ship at the Desk's 480x272 size, each with provenance naming a
 * public-domain or CC0 reference photo (plan Task 20).
 * Kills: a missing scene, a wrong size, provenance without a licensed source.
 */
final class CityArtTest extends TestCase
{
    private const SCENES = ['les', 'bronx', 'harlem', 'times', 'coney', 'queens', 'patrol'];

    public function testEverySceneShipsAt480x272WithProvenance(): void
    {
        foreach (self::SCENES as $id) {
            $png = __DIR__.'/../Assets/art/city/'.$id.'.png';
            $this->assertFileExists($png);
            $this->assertSame([480, 272], array_slice(getimagesize($png), 0, 2), $id);

            $meta = json_decode(file_get_contents(__DIR__.'/../Assets/art/city/'.$id.'.json'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($id, $meta['id']);
            $this->assertTrue($meta['ai_generated']);
            $this->assertContains($meta['reference']['licence'], ['Public domain', 'CC0']);
            $this->assertStringStartsWith('https://commons.wikimedia.org/', $meta['reference']['description_page']);
        }
    }
}
