<?php
/**
 * Copyright Blokbay. Licensed under the MIT License, see LICENSE.txt.
 */
declare(strict_types=1);

namespace Blokbay\Tickets\Model;

/**
 * Shares of the revenue of an event and the split plan of an order: pure logic, no Magento calls (unit tested).
 *
 * Same rules and rounding as the Blokbay Crypto Tickets plugin for WooCommerce and the "split" field of the Blokbay API:
 * at most 7 wallets per payment (the main one plus 6), every amount in minor units (cents, or yen for JPY), percentages
 * in basis points (25.5% = 2550). Each event gives its partners their percentage; the organizer (or the main wallet of
 * the store) gets the rest. An order can hold several events: the parts of the same wallet are added up. Shipping, fees
 * and rounding of the store go to the main wallet. The 1% fee of Blokbay is withheld from every wallet in proportion,
 * so every wallet receives its share minus the same 1%. The wallet that gets the most becomes the "rest" recipient of
 * the API and absorbs the rounding, so the parts always add up to the exact total.
 */
class Shares
{
    /**
     * Wallets in one payment, the main one included (limit of the Blokbay service).
     */
    public const MAX_RECIPIENTS = 7;

    /**
     * Partners of one event besides the organizer.
     */
    public const MAX_PARTNERS = 6;

    /**
     * Blokbay fee on the net amount of each wallet (101 bps on the net = 1.00% of the price paid).
     */
    public const FEE_BPS = 101;

    /**
     * Placeholder of the main wallet of the store when it is not set in the settings.
     */
    public const MAIN = 'main';

    /**
     * Smallest amount for one wallet, in minor units of each currency (1 USD or the equivalent).
     */
    public const MIN_PART = ['USD' => 100, 'EUR' => 100, 'GBP' => 100, 'CHF' => 100, 'JPY' => 200, 'CAD' => 200,
        'AUD' => 200, 'SGD' => 200, 'HKD' => 1000, 'AED' => 400];

    /**
     * Smallest order that can be split, in minor units (10 USD or the equivalent).
     */
    public const MIN_TOTAL = ['USD' => 1000, 'EUR' => 1000, 'GBP' => 1000, 'CHF' => 1000, 'JPY' => 1700,
        'CAD' => 1500, 'AUD' => 1700, 'SGD' => 1500, 'HKD' => 8000, 'AED' => 3700];

    /**
     * @param Wallet $wallet
     */
    public function __construct(private readonly Wallet $wallet)
    {
    }

    /**
     * Percentage typed by the organizer ("25", "25.5", "25,50") in basis points, 0 when not valid.
     *
     * @param mixed $value
     * @return int
     */
    public function bps($value): int
    {
        $s = trim(str_replace(',', '.', is_scalar($value) ? (string) $value : ''));
        if (!preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/', $s, $m)) {
            return 0;
        }
        $bps = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
        return ($bps > 0 && $bps <= 10000) ? $bps : 0;
    }

    /**
     * Basis points as a percentage text ("25.5").
     *
     * @param int $bps
     * @return string
     */
    public function pct(int $bps): string
    {
        return rtrim(rtrim(number_format($bps / 100, 2, '.', ''), '0'), '.');
    }

    /**
     * Checks the shares of one event.
     *
     * Input: organizer_name, organizer_wallet (optional, main wallet when empty), partners (rows with name, wallet,
     * share). Empty rows are ignored. Errors: row number (0 = whole event) and code (wallet_format, wallet_checksum,
     * wallet_zero, wallet_empty, duplicate, share, sum, too_many).
     *
     * @param array $raw
     * @return array ['config' => array|null, 'errors' => array]
     */
    public function normalize(array $raw): array
    {
        $errors = [];
        $orgRaw = trim((string) ($raw['organizer_wallet'] ?? ''));
        $org = $orgRaw === '' ? '' : $this->wallet->normalize($orgRaw);
        $partners = [];
        $seen = [];
        $sum = 0;
        if ($orgRaw !== '' && $org === '') {
            $errors[] = ['row' => 0, 'code' => 'wallet_' . $this->wallet->problem($orgRaw)];
        }
        if ($org !== '') {
            $seen[strtolower($org)] = true;
        }
        $rows = isset($raw['partners']) && is_array($raw['partners']) ? array_values($raw['partners']) : [];
        foreach ($rows as $i => $p) {
            $row = $i + 1;
            $name = $this->cleanName($p['name'] ?? '');
            $wraw = trim((string) ($p['wallet'] ?? ''));
            $share = trim((string) ($p['share'] ?? ''));
            if ($name === '' && $wraw === '' && $share === '') {
                continue;
            }
            if (count($partners) >= self::MAX_PARTNERS) {
                $errors[] = ['row' => $row, 'code' => 'too_many'];
                break;
            }
            $w = $this->wallet->normalize($wraw);
            if ($w === '') {
                $errors[] = ['row' => $row, 'code' => 'wallet_' . $this->wallet->problem($wraw)];
                continue;
            }
            if (isset($seen[strtolower($w)])) {
                $errors[] = ['row' => $row, 'code' => 'duplicate'];
                continue;
            }
            $bps = $this->bps($share);
            if (!$bps || $bps >= 10000) {
                $errors[] = ['row' => $row, 'code' => 'share'];
                continue;
            }
            $seen[strtolower($w)] = true;
            $sum += $bps;
            $partners[] = ['name' => $name, 'wallet' => $w, 'bps' => $bps];
        }
        if ($sum > 10000) {
            $errors[] = ['row' => 0, 'code' => 'sum'];
        }
        if ($errors) {
            return ['config' => null, 'errors' => $errors];
        }
        return [
            'config' => [
                'organizer_name' => $this->cleanName($raw['organizer_name'] ?? ''),
                'organizer_wallet' => $org,
                'partners' => $partners,
            ],
            'errors' => [],
        ];
    }

    /**
     * Name of a recipient: plain text, at most 80 characters.
     *
     * @param mixed $value
     * @return string
     */
    public function cleanName($value): string
    {
        $s = is_scalar($value)
            ? trim((string) preg_replace('/[\x00-\x1F\x7F<>]/u', '', (string) preg_replace('/<[^>]*>/', '', (string) $value)))
            : '';
        return function_exists('mb_substr') ? mb_substr($s, 0, 80) : substr($s, 0, 80);
    }

    /**
     * True when the event has at least one partner.
     *
     * @param mixed $config
     * @return bool
     */
    public function hasPartners($config): bool
    {
        return is_array($config) && !empty($config['partners']);
    }

    /**
     * Recipients of one event with their basis points: partners and, when they do not take 100%, the organizer (or
     * the main wallet) with the rest.
     *
     * @param array $config
     * @param string $mainWallet
     * @param string $mainName
     * @return array[]
     */
    public function eventRecipients(array $config, string $mainWallet, string $mainName = ''): array
    {
        $out = [];
        $sum = 0;
        $org = (string) ($config['organizer_wallet'] ?? '');
        $name = ($config['organizer_name'] ?? '') !== '' ? (string) $config['organizer_name'] : $mainName;
        foreach (isset($config['partners']) && is_array($config['partners']) ? $config['partners'] : [] as $p) {
            $sum += (int) $p['bps'];
            $out[] = ['wallet' => (string) $p['wallet'], 'name' => (string) $p['name'], 'bps' => (int) $p['bps'],
                'organizer' => false];
        }
        if ($sum < 10000) {
            array_unshift($out, ['wallet' => $org !== '' ? $org : $mainWallet, 'name' => $name,
                'bps' => 10000 - $sum, 'organizer' => true]);
        }
        return $out;
    }

    /**
     * Splits an amount by basis points with the largest remainder method: the parts always add up to the amount.
     *
     * @param int $amount
     * @param int[] $bps
     * @return int[]
     */
    public function allocate(int $amount, array $bps): array
    {
        $parts = [];
        $rem = [];
        $given = 0;
        foreach (array_values($bps) as $i => $b) {
            $exact = $amount * (int) $b;
            $parts[$i] = intdiv($exact, 10000);
            $rem[$i] = $exact - $parts[$i] * 10000;
            $given += $parts[$i];
        }
        $left = $amount - $given;
        arsort($rem);
        foreach (array_keys($rem) as $i) {
            if ($left <= 0) {
                break;
            }
            ++$parts[$i];
            --$left;
        }
        return $parts;
    }

    /**
     * Blokbay fee of a payment in minor units, as computed by the service (fee on the net: total * 101 / 10101).
     *
     * @param int $total
     * @return int
     */
    public function fee(int $total): int
    {
        return intdiv($total * self::FEE_BPS, 10000 + self::FEE_BPS);
    }

    /**
     * Split plan of an order.
     *
     * Input: total (minor units, with shipping and fees), currency, main_wallet (checksummed or ''), main_name,
     * lines (event, event_name, ticket, qty, gross in minor units, config). Mode "single" (normal payment), "split"
     * (recipients for the "split" field) or "manual" (cannot be split: the parts to pay by hand, with the reason).
     *
     * @param array $in
     * @return array mode, error, recipients (wallet, name, rest, gross, net), fee, events
     */
    public function plan(array $in): array
    {
        $total = (int) $in['total'];
        $currency = strtoupper((string) $in['currency']);
        $main = (string) ($in['main_wallet'] ?? '');
        $mname = (string) ($in['main_name'] ?? '');
        $gross = [];
        $events = [];
        $any = false;
        $sum = 0;
        $add = static function (string $wallet, string $name, int $amount) use (&$gross) {
            $k = strtolower($wallet);
            if (!isset($gross[$k])) {
                $gross[$k] = ['wallet' => $wallet, 'name' => $name, 'gross' => 0];
            } elseif ($gross[$k]['name'] === '' && $name !== '') {
                $gross[$k]['name'] = $name;
            }
            $gross[$k]['gross'] += $amount;
        };
        foreach (isset($in['lines']) && is_array($in['lines']) ? $in['lines'] : [] as $l) {
            $amount = max(0, (int) $l['gross']);
            $sum += $amount;
            $cfg = isset($l['config']) && is_array($l['config']) ? $l['config'] : [];
            $key = (string) $l['event'];
            if (!isset($events[$key])) {
                $events[$key] = ['name' => (string) $l['event_name'], 'qty' => 0, 'gross' => 0, 'ticket' => false,
                    'parts' => []];
            }
            $events[$key]['ticket'] = $events[$key]['ticket'] || !empty($l['ticket']);
            $events[$key]['qty'] += max(0, (int) $l['qty']);
            $events[$key]['gross'] += $amount;
            $recipients = $this->eventRecipients($cfg, $main !== '' ? $main : self::MAIN, $mname);
            if ($this->hasPartners($cfg)
                || (($cfg['organizer_wallet'] ?? '') !== '' && !$this->same($cfg['organizer_wallet'], $main))
            ) {
                $any = true;
            }
            foreach ($this->allocate($amount, array_column($recipients, 'bps')) as $i => $part) {
                $add($recipients[$i]['wallet'], $recipients[$i]['name'], $part);
                $wk = strtolower($recipients[$i]['wallet']);
                $events[$key]['parts'][$wk] = ($events[$key]['parts'][$wk] ?? 0) + $part;
                $events[$key]['names'][$wk] = $recipients[$i]['name'];
                $events[$key]['wallets'][$wk] = $recipients[$i]['wallet'];
            }
        }
        if (!$any) {
            return $this->single($events, $total);
        }
        $extra = $total - $sum; // Shipping, fees and rounding of the store: main wallet.
        if ($extra !== 0) {
            $add($main !== '' ? $main : self::MAIN, $mname, $extra);
        }
        if ($main === '' && isset($gross[strtolower(self::MAIN)]) && $gross[strtolower(self::MAIN)]['gross'] !== 0) {
            // Part of the order belongs to the main wallet of the store, which is not set.
            return $this->manual('main_wallet', $gross, $events, $total);
        }
        foreach ($gross as $k => $g) {
            if ($g['gross'] < 0) {
                return $this->manual('total', $gross, $events, $total);
            }
            if ($g['gross'] === 0) {
                unset($gross[$k]);
            }
        }
        if (count($gross) < 2) {
            // One wallet only: the main wallet is a normal payment, any other needs a second wallet to be split.
            $only = reset($gross);
            if ($only && $this->same($only['wallet'], $main)) {
                return $this->single($events, $total);
            }
            return $this->manual('one_wallet', $gross, $events, $total);
        }
        if (count($gross) > self::MAX_RECIPIENTS) {
            return $this->manual('too_many', $gross, $events, $total);
        }
        if ($total < (self::MIN_TOTAL[$currency] ?? 1000)) {
            return $this->manual('amount', $gross, $events, $total);
        }
        $recipients = $this->net($gross, $total, $main);
        $min = self::MIN_PART[$currency] ?? 100;
        foreach ($recipients as $r) {
            if ($r['net'] < $min) {
                return $this->manual('min', $gross, $events, $total);
            }
        }
        return ['mode' => 'split', 'error' => '', 'recipients' => $recipients, 'fee' => $this->fee($total),
            'events' => $this->netEvents($events, $total)];
    }

    /**
     * Plan of a normal payment.
     *
     * @param array $events
     * @param int $total
     * @return array
     */
    private function single(array $events, int $total): array
    {
        return ['mode' => 'single', 'error' => '', 'recipients' => [], 'fee' => $this->fee($total),
            'events' => $this->netEvents($events, $total)];
    }

    /**
     * Net amounts of the recipients: the largest gross is the "rest" recipient and absorbs the rounding.
     *
     * @param array $gross
     * @param int $total
     * @param string $main
     * @return array[]
     */
    private function net(array $gross, int $total, string $main): array
    {
        $fee = $this->fee($total);
        $net = $total - $fee;
        $pkey = null;
        $pbest = -1;
        foreach ($gross as $k => $g) {
            if ($g['gross'] > $pbest || ($g['gross'] === $pbest && $this->same($g['wallet'], $main))) {
                $pkey = $k;
                $pbest = $g['gross'];
            }
        }
        $out = [];
        $given = 0;
        foreach ($gross as $k => $g) {
            if ($k === $pkey) {
                continue;
            }
            $part = $total > 0 ? intdiv($g['gross'] * $net, $total) : 0;
            $given += $part;
            $out[] = ['wallet' => $g['wallet'], 'name' => $g['name'], 'rest' => false, 'gross' => $g['gross'],
                'net' => $part];
        }
        array_unshift($out, ['wallet' => $gross[$pkey]['wallet'], 'name' => $gross[$pkey]['name'], 'rest' => true,
            'gross' => $gross[$pkey]['gross'], 'net' => $net - $given]);
        return $out;
    }

    /**
     * Plan of an order that cannot be split: every wallet with its part, to pay by hand.
     *
     * @param string $error
     * @param array $gross
     * @param array $events
     * @param int $total
     * @return array
     */
    private function manual(string $error, array $gross, array $events, int $total): array
    {
        $fee = $this->fee($total);
        $out = [];
        foreach ($gross as $g) {
            if ($g['gross'] > 0) {
                $out[] = ['wallet' => $g['wallet'], 'name' => $g['name'], 'rest' => false, 'gross' => $g['gross'],
                    'net' => $total > 0 ? intdiv($g['gross'] * ($total - $fee), $total) : 0];
            }
        }
        return ['mode' => 'manual', 'error' => $error, 'recipients' => $out, 'fee' => $fee,
            'events' => $this->netEvents($events, $total)];
    }

    /**
     * Events with the net part of each wallet (for the summary).
     *
     * @param array $events
     * @param int $total
     * @return array
     */
    private function netEvents(array $events, int $total): array
    {
        $ratio = $total - $this->fee($total);
        foreach ($events as $k => $e) {
            $parts = [];
            foreach ($e['parts'] as $wk => $g) {
                $parts[] = [
                    'wallet' => $e['wallets'][$wk] ?? $wk,
                    'name' => $e['names'][$wk] ?? '',
                    'gross' => $g,
                    'net' => $total > 0 ? intdiv($g * $ratio, $total) : 0,
                ];
            }
            $events[$k] = ['name' => $e['name'], 'qty' => $e['qty'], 'gross' => $e['gross'], 'ticket' => $e['ticket'],
                'parts' => $parts];
        }
        return $events;
    }

    /**
     * Same wallet (case-insensitive), false when the first one is empty.
     *
     * @param mixed $a
     * @param mixed $b
     * @return bool
     */
    public function same($a, $b): bool
    {
        return (string) $a !== '' && strtolower((string) $a) === strtolower((string) $b);
    }

    /**
     * Minor units as a decimal string ("1234" with 2 decimals = "12.34").
     *
     * @param int $minor
     * @param int $decimals
     * @return string
     */
    public function minorStr(int $minor, int $decimals): string
    {
        if ($decimals === 0) {
            return (string) $minor;
        }
        $neg = $minor < 0;
        $s = str_pad((string) abs($minor), $decimals + 1, '0', STR_PAD_LEFT);
        return ($neg ? '-' : '') . substr($s, 0, -$decimals) . '.' . substr($s, -$decimals);
    }

    /**
     * Decimal amount in minor units.
     *
     * @param mixed $value
     * @param int $decimals
     * @return int
     */
    public function toMinor($value, int $decimals): int
    {
        return (int) round((float) $value * (10 ** $decimals));
    }

    /**
     * Plan as stored for the order: wallets are public addresses, names are those typed by the organizer; no buyer
     * data. Not split: the part of the main wallet is the payment itself and is left out.
     *
     * @param array $plan
     * @param int $dec
     * @param bool $split
     * @param string $reason
     * @param string $main
     * @return array
     */
    public function storedPlan(array $plan, int $dec, bool $split, string $reason, string $main): array
    {
        $recipients = [];
        foreach ($plan['recipients'] as $r) {
            if (!$split && ($this->same($r['wallet'], $main) || $r['wallet'] === self::MAIN)) {
                continue;
            }
            $recipients[] = [
                'wallet' => $r['wallet'],
                'name' => $r['name'],
                'rest' => $split && $r['rest'],
                'amount' => $split && $r['rest'] ? null : $this->minorStr((int) $r['net'], $dec),
            ];
        }
        $events = [];
        foreach ($plan['events'] as $key => $e) {
            $parts = [];
            foreach ($e['parts'] as $p) {
                $parts[] = ['wallet' => $p['wallet'] === self::MAIN ? '' : $p['wallet'], 'name' => $p['name'],
                    'net' => (int) $p['net']];
            }
            $events[(string) $key] = ['name' => $e['name'], 'qty' => (int) $e['qty'], 'gross' => (int) $e['gross'],
                'ticket' => !empty($e['ticket']), 'parts' => $parts];
        }
        return ['mode' => $split ? 'split' : 'single', 'reason' => $reason, 'recipients' => $recipients,
            'events' => $events, 'decimals' => $dec];
    }

    /**
     * Recipients of a split plan in the format of the "split" field of the API.
     *
     * @param array $plan
     * @param int $dec
     * @return array[]
     */
    public function apiSplit(array $plan, int $dec): array
    {
        $out = [];
        foreach ($plan['recipients'] as $r) {
            $row = ['wallet' => $r['wallet']];
            if ($r['name'] !== '') {
                $row['name'] = $r['name'];
            }
            if ($r['rest']) {
                $row['rest'] = true;
            } else {
                $row['role'] = 'other';
                $row['amount'] = $this->minorStr((int) $r['net'], $dec);
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Recipients of a payment of the API (fields kind and split): lowercase wallet => amount ('' for the rest).
     *
     * @param mixed $raw
     * @return array|null null when the payment is not a split payment
     */
    public function paymentRecipients($raw): ?array
    {
        if (!is_array($raw) || ($raw['kind'] ?? '') !== 'split' || !isset($raw['split']) || !is_array($raw['split'])) {
            return null;
        }
        $out = [];
        foreach ($raw['split'] as $r) {
            $w = is_array($r) ? $this->wallet->normalize($r['wallet'] ?? '') : '';
            if ($w === '') {
                return null;
            }
            $out[strtolower($w)] = !empty($r['rest']) ? ''
                : (isset($r['amount']) && is_scalar($r['amount']) ? (string) $r['amount'] : 'x');
        }
        return $out;
    }

    /**
     * True when two recipient lists (from paymentRecipients() or sentRecipients()) are the same, in any order.
     *
     * @param array|null $a
     * @param array|null $b
     * @return bool
     */
    public function sameRecipients(?array $a, ?array $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }
        ksort($a);
        ksort($b);
        return $a === $b;
    }

    /**
     * Recipients sent in the "split" field or stored in a plan, in the form of paymentRecipients().
     *
     * @param array $rows
     * @return array
     */
    public function sentRecipients(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[strtolower((string) $r['wallet'])] = !empty($r['rest']) ? '' : (string) $r['amount'];
        }
        return $out;
    }

    /**
     * Summary of paid orders by currency and event (only events marked as tickets), parts paid automatically or by
     * hand.
     *
     * @param array $sum
     * @param array $stored
     * @param string $currency
     * @param string $main
     * @return void
     */
    public function addToSummary(array &$sum, array $stored, string $currency, string $main): void
    {
        $split = ($stored['mode'] ?? '') === 'split';
        foreach (isset($stored['events']) && is_array($stored['events']) ? $stored['events'] : [] as $key => $e) {
            if (empty($e['ticket'])) {
                continue;
            }
            if (!isset($sum[$currency][$key])) {
                $sum[$currency][$key] = ['name' => (string) $e['name'], 'qty' => 0, 'gross' => 0, 'orders' => 0,
                    'parts' => []];
            }
            $row = &$sum[$currency][$key];
            $row['qty'] += (int) $e['qty'];
            $row['gross'] += (int) $e['gross'];
            ++$row['orders'];
            foreach (isset($e['parts']) && is_array($e['parts']) ? $e['parts'] : [] as $p) {
                $isMain = (string) $p['wallet'] === '' || $this->same($p['wallet'], $main);
                $wk = $isMain ? '' : strtolower((string) $p['wallet']);
                if (!isset($row['parts'][$wk])) {
                    $row['parts'][$wk] = ['wallet' => $isMain ? '' : (string) $p['wallet'], 'name' => (string) $p['name'],
                        'auto' => 0, 'manual' => 0];
                }
                if ($split || $isMain) {
                    $row['parts'][$wk]['auto'] += (int) $p['net'];
                } else {
                    $row['parts'][$wk]['manual'] += (int) $p['net'];
                }
            }
            unset($row);
        }
    }
}
