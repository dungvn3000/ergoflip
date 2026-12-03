<?php

use App\Libraries\House;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * House::side decides who won: the player's pick read from R4 of the game box (no node).
 *
 * @internal
 */
final class HouseSideTest extends CIUnitTestCase
{
    public function testReadsTheSidesItWrites(): void
    {
        $this->assertSame('0201', House::sideReg('HEAD'));
        $this->assertSame('0200', House::sideReg('TAIL'));
        $this->assertSame('HEAD', House::side(House::sideReg('HEAD')));
        $this->assertSame('TAIL', House::side(House::sideReg('TAIL')));
    }

    public function testNodeRegisterShape(): void
    {
        $this->assertSame('HEAD', House::side(['serializedValue' => '0201']));
        $this->assertSame('TAIL', House::side(['serializedValue' => '0200']));
    }

    public function testAnythingElseIsNoSide(): void
    {
        $this->assertSame('', House::side('0202'));   // a Byte, but neither side
        $this->assertSame('', House::side('02ff'));   // Byte -1
        $this->assertSame('', House::side('0402'));   // Int 1: right value, wrong type
        $this->assertSame('', House::side('0101'));   // Boolean true
        $this->assertSame('', House::side(''));       // missing R4
        $this->assertSame('', House::side('zz'));     // not hex
        $this->assertSame('', House::side('02'));     // truncated
    }
}
