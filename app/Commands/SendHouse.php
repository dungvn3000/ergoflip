<?php

namespace App\Commands;

use App\Libraries\House;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Ergo\Wallet;
use InvalidArgumentException;
use RuntimeException;

/**
 * Sends ERG out of the house wallet, from the boxes no open offer uses, biggest first (the reserve that ergoflip:split
 * leaves, then free small boxes when it is not enough). Boxes of open offers stay untouched. Shows what it will do and asks first.
 */
class SendHouse extends BaseCommand
{
    protected $group       = 'ErgoFlip';
    protected $name        = 'ergoflip:send';
    protected $description = 'Send ERG from the free house boxes to an address (asks first).';
    protected $usage       = 'ergoflip:send <address> [<ERG>] [--keep <ERG>] [--dry-run] [--yes]';
    protected $arguments   = [
        'address' => 'Where to send.',
        'ERG'     => 'Amount in ERG (or --keep).',
    ];
    protected $options = [
        '--keep'    => 'Instead of an amount: send everything but this many ERG of the whole house wallet.',
        '--dry-run' => 'Build and sign the transaction, do not send it.',
        '--yes'     => 'Do not ask for confirmation.',
    ];

    public function run(array $params)
    {
        try {
            $this->send($params);
        } catch (RuntimeException|InvalidArgumentException $e) {
            CLI::error($e->getMessage());
            return EXIT_ERROR;
        }
        return EXIT_SUCCESS;
    }

    private function send(array $params): void
    {
        $to = $params[0] ?? throw new InvalidArgumentException('usage: php spark ' . $this->usage);
        if (! Wallet::isValidAddress($to, House::network())) throw new InvalidArgumentException('not a ' . House::network() . " address: $to");
        $address = House::address();
        if ($to === $address) throw new InvalidArgumentException('that is the house address itself');
        $keep = CLI::getOption('keep');
        if ((($params[1] ?? null) === null) === ($keep === null)) throw new InvalidArgumentException('give an amount in ERG or --keep <ERG>, not both');

        $house = House::wallet();
        $boxes = array_values(array_filter($house->boxes($address), fn ($b) => empty($b['assets']))); // tokens stay where they are
        $total = array_sum(array_map(fn ($b) => (int) $b['value'], $boxes));
        $reserved = House::openOfferBoxIds();
        $free = array_values(array_filter($boxes, fn ($b) => ! isset($reserved[$b['boxId']])));
        usort($free, fn ($a, $b) => (int) $b['value'] <=> (int) $a['value']);
        if (! $free) throw new RuntimeException('no house box free of open offers');

        $amount = $keep !== null ? $total - (int) Wallet::toNano((string) $keep) - House::FEE : (int) Wallet::toNano((string) $params[1]);
        if ($amount < House::MIN_BOX) throw new RuntimeException('nothing to send: the house has ' . Wallet::fromNano($total) . ' ERG');
        // free boxes, biggest first, until they pay it all: what is left over must be nothing or a valid box
        $picked = [];
        $sum = 0;
        foreach ($free as $b) {
            $picked[] = $b;
            $sum += (int) $b['value'];
            $change = $sum - $amount - House::FEE;
            if ($change === 0 || $change >= House::MIN_BOX) break;
        }
        $change = $sum - $amount - House::FEE;
        // every free box is in $sum here: the rest of $total is boxes of offers opened in the last hour
        if ($change < 0) {
            throw new RuntimeException(sprintf('the free house boxes hold %s ERG (%s ERG more in offers opened in the last hour): they cannot pay %s ERG + fee (send less)',
                Wallet::fromNano($sum), Wallet::fromNano($total - $sum), Wallet::fromNano($amount)));
        }
        if ($change > 0 && $change < House::MIN_BOX) {
            throw new RuntimeException(sprintf('sending %s ERG would leave %s ERG of change, under the smallest box (%s ERG): send a little less, or %s ERG to leave none',
                Wallet::fromNano($amount), Wallet::fromNano($change), Wallet::fromNano(House::MIN_BOX), Wallet::fromNano($amount + $change)));
        }

        $dryRun = (bool) CLI::getOption('dry-run');
        CLI::write(sprintf('Send %s ERG to %s, from %s (%s ERG). The house keeps %s ERG.',
            Wallet::fromNano($amount), $to, count($picked) === 1 ? 'box ' . substr($picked[0]['boxId'], 0, 12) : count($picked) . ' boxes',
            Wallet::fromNano($sum), Wallet::fromNano($total - $amount - House::FEE)));
        if (! $dryRun && ! CLI::getOption('yes') && CLI::prompt('Send it?', ['n', 'y']) !== 'y') {
            CLI::write('Not sent.');
            return;
        }
        $r = $house->send($to, (string) $amount, inputs: array_column($picked, 'boxId'), dryRun: $dryRun);
        CLI::write('tx: ' . $r['txId'] . ($dryRun ? ' (dry run, not sent)' : ''));
    }
}
