<?php

use App\Libraries\NotEnoughErg;
use App\Libraries\Offer;
use App\Libraries\PublicError;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Box picking of an offer (no node, no CLI).
 *
 * @internal
 */
final class OfferTest extends CIUnitTestCase
{
    private const ERG = 1_000_000_000;
    private const MIN = 1_000_000; // House::MIN_BOX

    private static function box(string $id, int $value, bool $token = false): array
    {
        return ['boxId' => $id, 'value' => (string) $value, 'assets' => $token ? [['tokenId' => 't', 'amount' => '1']] : []];
    }

    private static function ids(array $boxes): array
    {
        return array_column($boxes, 'boxId');
    }

    public function testHouseSingleBoxExactOrWithValidChange(): void
    {
        $this->assertSame(['a'], self::ids(Offer::pickHouseBoxes([self::box('a', self::ERG)], self::ERG, null)));
        $this->assertSame(['b'], self::ids(Offer::pickHouseBoxes([self::box('a', self::ERG + 1), self::box('b', self::ERG + self::MIN)], self::ERG, null)), 'change below the box minimum is not a fit');
    }

    public function testHouseKeepsTheBiggestBoxAsReserve(): void
    {
        $boxes = [self::box('reserve', 488 * self::ERG), self::box('a', 2 * self::ERG), self::box('b', 2 * self::ERG)];
        for ($i = 0; $i < 50; $i++) {
            $this->assertNotSame(['reserve'], self::ids(Offer::pickHouseBoxes($boxes, self::ERG, null)), 'other boxes fit: the reserve stays out');
        }
        $this->assertSame(['reserve'], self::ids(Offer::pickHouseBoxes([self::box('reserve', 488 * self::ERG), self::box('small', self::ERG / 2)], self::ERG, null)), 'only the reserve fits: it is used');
    }

    public function testHouseNeverUsesTokenBoxes(): void
    {
        $this->expectException(PublicError::class);
        Offer::pickHouseBoxes([self::box('t', 5 * self::ERG, true)], self::ERG, null);
    }

    public function testHouseCombinesBiggestFirst(): void
    {
        $boxes = [self::box('s', self::ERG / 4), self::box('m', self::ERG / 2), self::box('l', self::ERG * 3 / 4)];
        $this->assertSame(['l', 'm'], self::ids(Offer::pickHouseBoxes($boxes, self::ERG, null)));
    }

    public function testHouseCannotCover(): void
    {
        $this->expectExceptionMessage('the house cannot cover this bet right now');
        Offer::pickHouseBoxes([self::box('a', self::ERG / 2)], self::ERG, null);
    }

    public function testHouseReuseTakesExactlyTheOpenOffersBoxes(): void
    {
        $boxes = [self::box('a', 2 * self::ERG), self::box('b', 2 * self::ERG)];
        $this->assertSame(['b'], self::ids(Offer::pickHouseBoxes($boxes, self::ERG, ['b'])));
    }

    public function testHouseReuseBoxGone(): void
    {
        $this->expectExceptionMessage('house box is gone');
        Offer::pickHouseBoxes([self::box('a', 2 * self::ERG)], self::ERG, ['x']);
    }

    public function testHouseReuseCannotCoverNewBet(): void
    {
        $this->expectExceptionMessage('cannot cover this bet');
        Offer::pickHouseBoxes([self::box('a', self::ERG)], 2 * self::ERG, ['a']);
    }

    public function testPlayerSmallestSingleBox(): void
    {
        $boxes = [self::box('big', 10 * self::ERG), self::box('ok', 2 * self::ERG), self::box('small', self::ERG / 2)];
        $this->assertSame(['ok'], self::ids(Offer::pickPlayerBoxes($boxes, self::ERG)));
    }

    public function testPlayerCombinesPlainBoxesBiggestFirst(): void
    {
        $boxes = [self::box('a', self::ERG / 4), self::box('b', self::ERG / 2), self::box('c', self::ERG / 2), self::box('t', 9 * self::ERG, true)];
        $this->assertSame(['b', 'c'], self::ids(Offer::pickPlayerBoxes($boxes, self::ERG)), 'the token box stays home');
    }

    public function testPlayerTokensOnlyWhenNeededAndThenWithChange(): void
    {
        // exact sum with a token box riding along is refused: its tokens need a change box
        $boxes = [self::box('p', self::ERG / 2), self::box('t', self::ERG / 2, true)];
        $this->expectException(NotEnoughErg::class);
        Offer::pickPlayerBoxes($boxes, self::ERG);
    }

    public function testPlayerTokenBoxWithValidChange(): void
    {
        $boxes = [self::box('p', self::ERG / 2), self::box('t', self::ERG, true)];
        $this->assertSame(['t', 'p'], self::ids(Offer::pickPlayerBoxes($boxes, self::ERG)));
    }

    public function testPlayerNotEnough(): void
    {
        $this->expectException(NotEnoughErg::class);
        Offer::pickPlayerBoxes([self::box('a', self::ERG / 2)], self::ERG);
    }
}
