<?php

namespace App\Commands;

use App\Libraries\House;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use ErgoWallet;
use RuntimeException;

/** Shows the house wallet: address (to fund it), network, balance and how many boxes can take a max bet. */
class HouseInfo extends BaseCommand
{
    protected $group       = 'ErgoFlip';
    protected $name        = 'ergoflip:house';
    protected $description = 'Show the house wallet address, balance and boxes.';
    protected $usage       = 'ergoflip:house';

    public function run(array $params)
    {
        try {
            $address = House::address();
            CLI::write('Network:  ' . House::network());
            CLI::write('Address:  ' . CLI::color($address, 'green'));
            $house = House::wallet();
            $balance = $house->balance($address);
            CLI::write('Balance:  ' . ErgoWallet::fromNano((string) $balance['nanoErgs']) . ' ERG'
                . (($balance['unconfirmed']['nanoErgs'] ?? 0) ? ' (pending ' . ErgoWallet::fromNano((string) $balance['unconfirmed']['nanoErgs']) . ' ERG)' : ''));
            $boxes = $house->boxes($address);
            $maxBet = House::maxBet();
            $ready = count(array_filter($boxes, fn ($b) => empty($b['assets']) && ((int) $b['value'] === $maxBet || (int) $b['value'] - $maxBet >= House::MIN_BOX)));
            CLI::write('Boxes:    ' . count($boxes) . " ($ready can take a max bet of " . ErgoWallet::fromNano((string) $maxBet) . ' ERG)');
        } catch (RuntimeException $e) {
            CLI::error($e->getMessage());
            return EXIT_ERROR;
        }
        return EXIT_SUCCESS;
    }
}
