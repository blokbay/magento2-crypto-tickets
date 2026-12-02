<?php
/**
 * Copyright Blokbay. Licensed under the MIT License, see LICENSE.txt.
 */
declare(strict_types=1);

namespace Blokbay\Tickets\Model;

/**
 * EVM wallet addresses: format check and EIP-55 checksum (Keccak-256 in plain PHP, no extension needed).
 *
 * A typing error in a wallet address would send funds to the wrong place with no way back, so every address saved by
 * the administrator is checked here and stored in its checksummed form.
 */
class Wallet
{
    /**
     * Round constants of Keccak-f[1600], as [high 32 bits, low 32 bits].
     */
    private const RC = [
        [0x00000000, 0x00000001], [0x00000000, 0x00008082], [0x80000000, 0x0000808A], [0x80000000, 0x80008000],
        [0x00000000, 0x0000808B], [0x00000000, 0x80000001], [0x80000000, 0x80008081], [0x80000000, 0x00008009],
        [0x00000000, 0x0000008A], [0x00000000, 0x00000088], [0x00000000, 0x80008009], [0x00000000, 0x8000000A],
        [0x00000000, 0x8000808B], [0x80000000, 0x0000008B], [0x80000000, 0x00008089], [0x80000000, 0x00008003],
        [0x80000000, 0x00008002], [0x80000000, 0x00000080], [0x00000000, 0x0000800A], [0x80000000, 0x8000000A],
        [0x80000000, 0x80008081], [0x80000000, 0x00008080], [0x00000000, 0x80000001], [0x80000000, 0x80008008],
    ];

    /**
     * Rotation offsets, indexed by x + 5 * y.
     */
    private const ROT = [0, 1, 62, 28, 27, 36, 44, 6, 55, 20, 3, 10, 43, 25, 39, 41, 45, 15, 21, 8, 18, 2, 61, 56, 14];

    /**
     * Checksummed address, or an empty string when the value is not a valid address.
     *
     * Lowercase or uppercase addresses are accepted and checksummed; a mixed-case address must carry a correct
     * checksum (EIP-55). The zero address is refused.
     *
     * @param mixed $value
     * @return string
     */
    public function normalize($value): string
    {
        $s = is_scalar($value) ? trim((string) $value) : '';
        if (!preg_match('/^0x[0-9a-fA-F]{40}$/', $s)) {
            return '';
        }
        $hex = substr($s, 2);
        if (ltrim($hex, '0') === '') {
            return '';
        }
        $sum = $this->checksum($s);
        $mixed = preg_match('/[a-f]/', $hex) && preg_match('/[A-F]/', $hex);
        if ($mixed && $sum !== $s) {
            return '';
        }
        return $sum;
    }

    /**
     * Why a value is not a valid address: empty, format, zero, checksum ('' when valid).
     *
     * @param mixed $value
     * @return string
     */
    public function problem($value): string
    {
        $s = is_scalar($value) ? trim((string) $value) : '';
        if ($s === '') {
            return 'empty';
        }
        if (!preg_match('/^0x[0-9a-fA-F]{40}$/', $s)) {
            return 'format';
        }
        if (ltrim(substr($s, 2), '0') === '') {
            return 'zero';
        }
        return $this->normalize($s) === '' ? 'checksum' : '';
    }

    /**
     * EIP-55 checksummed form of a 0x address (format already checked).
     *
     * @param string $address
     * @return string
     */
    public function checksum(string $address): string
    {
        $low = strtolower(substr($address, 2));
        $hash = $this->keccak256($low);
        $out = '0x';
        for ($i = 0; $i < 40; $i++) {
            $c = $low[$i];
            $out .= (ctype_alpha($c) && hexdec($hash[$i]) >= 8) ? strtoupper($c) : $c;
        }
        return $out;
    }

    /**
     * Keccak-256 (the Ethereum hash, original padding 0x01) of a string, as lowercase hex.
     *
     * 64-bit lanes are kept as two 32-bit integers, so it runs the same on every PHP build.
     *
     * @param string $data
     * @return string
     */
    public function keccak256(string $data): string
    {
        $rate = 136;
        $pad = $rate - (strlen($data) % $rate);
        $data .= ($pad === 1) ? chr(0x81) : chr(0x01) . str_repeat(chr(0), $pad - 2) . chr(0x80);
        $st = array_fill(0, 25, [0, 0]);
        foreach (str_split($data, $rate) as $block) {
            for ($i = 0; $i < 17; $i++) {
                $w = unpack('V2', substr($block, $i * 8, 8));
                $st[$i][1] ^= $w[1];
                $st[$i][0] ^= $w[2];
            }
            $st = $this->permute($st);
        }
        $out = '';
        for ($i = 0; $i < 4; $i++) {
            $out .= pack('V2', $st[$i][1], $st[$i][0]);
        }
        return bin2hex($out);
    }

    /**
     * Rotates a 64-bit lane [hi, lo] left by $n bits.
     *
     * @param array $l
     * @param int $n
     * @return array
     */
    private function rotl(array $l, int $n): array
    {
        [$hi, $lo] = $l;
        if ($n >= 32) {
            [$hi, $lo] = [$lo, $hi];
            $n -= 32;
        }
        if ($n === 0) {
            return [$hi, $lo];
        }
        return [
            (($hi << $n) | ($lo >> (32 - $n))) & 0xFFFFFFFF,
            (($lo << $n) | ($hi >> (32 - $n))) & 0xFFFFFFFF,
        ];
    }

    /**
     * Keccak-f[1600] permutation.
     *
     * @param array $a
     * @return array
     */
    private function permute(array $a): array
    {
        for ($round = 0; $round < 24; $round++) {
            $c = [];
            for ($x = 0; $x < 5; $x++) {
                $c[$x] = [
                    $a[$x][0] ^ $a[$x + 5][0] ^ $a[$x + 10][0] ^ $a[$x + 15][0] ^ $a[$x + 20][0],
                    $a[$x][1] ^ $a[$x + 5][1] ^ $a[$x + 10][1] ^ $a[$x + 15][1] ^ $a[$x + 20][1],
                ];
            }
            for ($x = 0; $x < 5; $x++) {
                $r = $this->rotl($c[($x + 1) % 5], 1);
                $d = [$c[($x + 4) % 5][0] ^ $r[0], $c[($x + 4) % 5][1] ^ $r[1]];
                for ($y = 0; $y < 25; $y += 5) {
                    $a[$x + $y][0] ^= $d[0];
                    $a[$x + $y][1] ^= $d[1];
                }
            }
            $b = [];
            for ($x = 0; $x < 5; $x++) {
                for ($y = 0; $y < 5; $y++) {
                    $b[$y + 5 * ((2 * $x + 3 * $y) % 5)] = $this->rotl($a[$x + 5 * $y], self::ROT[$x + 5 * $y]);
                }
            }
            for ($x = 0; $x < 5; $x++) {
                for ($y = 0; $y < 25; $y += 5) {
                    $n1 = $b[(($x + 1) % 5) + $y];
                    $n2 = $b[(($x + 2) % 5) + $y];
                    $a[$x + $y] = [
                        ($b[$x + $y][0] ^ ((~$n1[0]) & $n2[0])) & 0xFFFFFFFF,
                        ($b[$x + $y][1] ^ ((~$n1[1]) & $n2[1])) & 0xFFFFFFFF,
                    ];
                }
            }
            $a[0][0] ^= self::RC[$round][0];
            $a[0][1] ^= self::RC[$round][1];
        }
        return $a;
    }
}
