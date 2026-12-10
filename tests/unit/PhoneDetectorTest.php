<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\Tests\unit;

use FoF\AntiSpam\ContentFilter\Detectors\PhoneDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class PhoneDetectorTest extends TestCase
{
    /**
     * @return iterable<string, array{string, array<string>}>
     */
    public static function phoneNumbers(): iterable
    {
        yield 'plus, spaced' => ['WhatsApp +91 98765 43210 for cheap followers', ['+91 98765 43210']];
        yield 'plus, dashed' => ['Call +1-234-567-8900 now', ['+1-234-567-8900']];
        yield 'plus, dotted' => ['Ring +44.20.7946.0958 today', ['+44.20.7946.0958']];
        yield 'plus, unbroken' => ['Text +12345678901', ['+12345678901']];
        yield 'double zero prefix' => ['Call 00 123 456 7890 today', ['00 123 456 7890']];
        yield 'trunk zero in brackets' => ['Ring +44 (0)20 7946 0958', ['+44 (0)20 7946 0958']];
        yield 'at the start' => ['+91 98765 43210 is my number', ['+91 98765 43210']];
        yield 'after punctuation' => ['Number:+91 98765 43210.', ['+91 98765 43210']];

        // Evasions the old pattern caught and the new one must keep catching.
        yield 'fullwidth digits' => ['Call ＋９１ ９８７６５ ４３２１０', ['＋９１ ９８７６５ ４３２１０']];
        yield 'arabic-indic digits' => ['اتصل +٩١٩٨٧٦٥٤٣٢١٠', ['+٩١٩٨٧٦٥٤٣٢١٠']];
        yield 'no-break spaces' => ["Call +91\u{00A0}98765\u{00A0}43210", ["+91\u{00A0}98765\u{00A0}43210"]];
        yield 'narrow no-break spaces' => ["Call +91\u{202F}98765\u{202F}43210", ["+91\u{202F}98765\u{202F}43210"]];
        yield 'space after the plus' => ['Call + 91 98765 43210', ['+ 91 98765 43210']];
        yield 'spaced dashes' => ['Call +91 - 98765 - 43210', ['+91 - 98765 - 43210']];
        yield 'en dash' => ["Call +91\u{2013}98765\u{2013}43210", ["+91\u{2013}98765\u{2013}43210"]];
        yield 'bracketed country code' => ['Call +(91) 98765 43210', ['+(91) 98765 43210']];
        yield 'glued to a word' => ['call+919876543210', ['+919876543210']];
        yield 'after a full stop' => ['tel.+919876543210', ['+919876543210']];
        yield 'followed by a word' => ['+919876543210WhatsApp me', ['+919876543210']];
        yield 'followed by an underscore' => ['+919876543210_', ['+919876543210']];
        yield 'followed by a year' => ['Call +919876543210 2024 only', ['+919876543210']];
        yield 'two numbers in a row' => ['+919876543210 919876543211', ['+919876543210']];
        yield 'no trailing space before a bracket' => ['Dial +14155552671 (E164)', ['+14155552671']];
        // A post that got through: colons are a separator people use too.
        yield 'colons in brackets' => ['Segera hubungi layanan di +62 (0815:9933:929) melalui WhatsApp', ['+62 (0815:9933:929']];
        yield 'colons' => ['Call +62:815:9933:929 today', ['+62:815:9933:929']];
        yield 'colons and spaces' => ['Call +62: 815: 9933: 929 today', ['+62: 815: 9933: 929']];
        yield 'zero-width space after a colon' => ["Call +62 (0815:9\u{200B}933:929)", ["+62 (0815:9\u{200B}933:929"]];
        yield 'colons between two-digit groups' => ['hubungi layanan bri di +62815:99:33:929 (belum terblokir)', ['+62815:99:33:929']];
        yield 'colons between two-digit groups, trunk zero kept' => ['Layanan Bank BRI di +620815:99:33:929. Atau di ATM', ['+620815:99:33:929']];
        yield 'colons between groups that read as hours' => ['Call +62815:12:34:929 today', ['+62815:12:34:929']];
        yield 'zero-width space after two digits' => ["Call +62 15:23\u{200B}456 789 today", ["+62 15:23\u{200B}456 789"]];
        yield 'zero-width space before a colon' => ["Call +6281\u{200B}5:99:33:929 today", ["+6281\u{200B}5:99:33:929"]];
        yield 'combining mark before a colon' => ["Call +6281\u{0301}5:99:33:929 today", ["+6281\u{0301}5:99:33:929"]];
    }

    #[Test]
    #[DataProvider('phoneNumbers')]
    public function it_finds_international_phone_numbers(string $content, array $expected): void
    {
        $this->assertSame($expected, PhoneDetector::extractPhoneNumbers($content));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notPhoneNumbers(): iterable
    {
        // Every one of these was read as a phone number, holding an ordinary post for approval.
        yield 'date and time' => ['Released 2008-12-01 12:30, still works'];
        yield 'grouped large number' => ['We have 100 000 000 rows in that table'];
        yield 'column of numbers' => ['memory: 1000 1000 1000 1000'];
        yield 'order number' => ['Order #10012345678 never arrived'];
        yield 'timestamp' => ['Timestamp 1700000000000 in ms'];
        yield 'arithmetic' => ['Answer is 3 + 4 - 5 - 6 - 7'];
        yield 'log line' => ['[2026-10-18 10:00:01] production.ERROR: 500 500 500'];
        yield 'version range' => ['Tested with +2.0.0 and 00.1.2'];
        yield 'short number' => ['Call +44 1234'];
        yield 'too long to be a number' => ['Hash +1234567890123456789'];
        yield 'plus inside a word' => ['Use c++11 or g++ 12345678901'];
        yield 'diff line' => ['+ 1 2 3 4 5 6 7 8 9'];
        yield 'time then a number' => ['At 12:00 1234567890 rows were read'];
        yield 'labelled zero-padded id' => ['ID:00123456789'];
        yield 'dashed zero-padded id' => ['INV-00123456789'];
        yield 'hashed zero-padded id' => ['Order #00123456789'];
        yield 'path segment' => ['GET /api/00123456789'];
        yield 'times after a number too short to be one' => ['Score +5 at 10:30:45:12'];
        yield 'zero-padded time' => ['Logged 12:00:00:00 1234 5678'];
        yield 'time range after a time zone' => ['Meet at GMT+1 18:30-20:30 tomorrow'];
        yield 'time range after a vote' => ['+1 12:30–14:30 works for me'];
        yield 'time range before midnight' => ['Kickoff GMT+2 09:05-23:59 today'];
        yield 'time with seconds' => ['+1 18:30:45 and 20:15:00 both work'];
        yield 'spaced time range' => ['Meet at GMT+1 09: 05–23: 59 tomorrow'];
        yield 'fullwidth time range' => ['Meet at GMT+1 ０９:０５–２３:５９ tomorrow'];
        yield 'minutes and seconds after a vote' => ['+1 45:30-47:15 in the video'];
    }

    #[Test]
    public function a_huge_run_of_digits_neither_errors_nor_hides_an_earlier_number(): void
    {
        // A run long enough to exhaust the regex engine's stack used to abort the whole match,
        // discarding the real number before it: content that breaks the detector got through.
        $content = 'Call +919876543210 now. +'.str_repeat('9', 100000);

        $this->assertSame(['+919876543210'], PhoneDetector::extractPhoneNumbers($content));
    }

    #[Test]
    #[DataProvider('notPhoneNumbers')]
    public function it_leaves_other_numbers_alone(string $content): void
    {
        $this->assertSame([], PhoneDetector::extractPhoneNumbers($content));
    }

    /**
     * @return iterable<string, array{string, array<string>}>
     */
    public static function localPhoneNumbers(): iterable
    {
        // The posts that got through: a WhatsApp number written the way people in Indonesia write it.
        yield 'indonesian mobile, dashed' => ['layanan BCA WhatsApp Halo BCA 0811-2506-6288 resmi BCA atau 1500888', ['0811-2506-6288']];
        yield 'after a bracketed short code' => ['Halo BCA melalui (1500888) 0811-2506-6288 tersedia 24 jam', ['0811-2506-6288']];
        yield 'twice' => ['WA 0811-2506-6288 atau 0821-4426-2630.', ['0811-2506-6288', '0821-4426-2630']];
        yield 'spaced' => ['Ring 07700 900123 now', ['07700 900123']];
        yield 'dotted' => ['WA 0811.2506.6288', ['0811.2506.6288']];
        yield 'unbroken' => ['WA 081125066288 sekarang', ['081125066288']];
        yield 'bracketed area code' => ['Kantor (021) 5555 1234', ['(021) 5555 1234']];
        yield 'landline' => ['Call 020 7946 0958', ['020 7946 0958']];
        yield 'pairs of digits' => ['Appelez le 01 23 45 67 89', ['01 23 45 67 89']];
        yield 'followed by a year' => ['WA 0811-2506-6288 2024', ['0811-2506-6288']];
        yield 'fullwidth digits' => ['WA ０８１１-２５０６-６２８８', ['０８１１-２５０６-６２８８']];
        yield 'colons' => ['WA 0815:9933:9290 sekarang', ['0815:9933:9290']];
        yield 'bracketed with colons, after a country code without a plus' => ['WA 62 (0815:9933:929)', ['(0815:9933:929']];
        // An international candidate too long to be a number is not a number, and must not take
        // the local one after it down with it.
        // Only the group glued to the word is lost, not the number before it.
        yield 'followed by a group glued to a word' => ['Call 07700 900123 24h', ['07700 900123']];
        yield 'after an overlong international candidate' => ['Hash +1234567890123456 0811-2506-6288', ['0811-2506-6288']];
    }

    #[Test]
    #[DataProvider('localPhoneNumbers')]
    public function it_finds_local_phone_numbers(string $content, array $expected): void
    {
        $this->assertSame($expected, PhoneDetector::extractLocalPhoneNumbers($content));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notLocalPhoneNumbers(): iterable
    {
        yield 'short code' => ['Call 1500888 any time'];
        yield 'day-first date and time' => ['Posted 01-02-2024 10:00'];
        yield 'day-first date, dotted' => ['Updated 01.02.2024 and again 03.04.2025'];
        yield 'iso date' => ['Released 2008-12-01 12:30'];
        yield 'version' => ['Upgrade to 0.12.3456 7890'];
        yield 'too short' => ['Dial 0811 2506'];
        yield 'too long' => ['Hash 012345678901234567'];
        yield 'run of zeros' => ['Balance 0000 0000 0000'];
        yield 'glued to a word' => ['ID0811-2506-6288'];
        yield 'labelled id' => ['ID:081125066288'];
        yield 'hashed id' => ['Order #081125066288'];
        yield 'dashed id' => ['INV-081125066288'];
        yield 'path segment' => ['GET /api/081125066288'];
        yield 'decimal' => ['Rate 3.0811250662'];
        yield 'ip address' => ['Server 010.123.456.789'];
        yield 'single-digit groups' => ['Steps 0 1 2 3 4 5 6 7 8 9'];
        yield 'query string' => ['See /page?ref=081125066288'];
        yield 'glued to letters after' => ['Ref 08123456789AB'];
        yield 'glued to an underscore after' => ['Ref 08123456789_x'];
        yield 'list of pairs' => ['Scores 05 12 23 34 45 56'];
        yield 'bracketed labelled id' => ['Invoice:(081125066288)'];
        yield 'clock times' => ['Open 08:30:00 to 09:45:00 daily'];
        yield 'clock time with milliseconds' => ['At 09:30:15:250 it failed'];
        yield 'two clock times' => ['Open 09:30:15 10:45 daily'];
        yield 'compressed ipv6 address' => ['Bind to 0123::45:6789 instead'];
        yield 'compressed ipv6 address ending in a gap' => ['Bind to 0123:45:6789:: instead'];
        yield 'ipv6 address with a group of letters' => ['Bind to 0123:45:6789:abcd:: instead'];
        // The cued extractor's: counting them again would score them twice.
        yield 'after a country code without a plus' => ['WhatsApp 62 0815 9933 9290'];
        // International numbers are the other extractor's: counting them again would score them twice.
        yield 'international with a trunk zero' => ['Call +62 0811-2506-6288'];
        yield 'international' => ['Call +44 20 7946 0958'];
    }

    #[Test]
    #[DataProvider('notLocalPhoneNumbers')]
    public function it_leaves_other_numbers_alone_when_looking_for_local_ones(string $content): void
    {
        $this->assertSame([], PhoneDetector::extractLocalPhoneNumbers($content));
    }

    #[Test]
    public function many_short_candidates_glued_to_a_word_are_read_in_linear_time(): void
    {
        // Each `0` after a space can start a candidate; a check that fails after the whole run
        // would read the rest of it again from every one of them.
        $content = rtrim(str_repeat('01 ', 21000)).'x';

        $start = microtime(true);
        $this->assertSame([], PhoneDetector::extractLocalPhoneNumbers($content));
        $this->assertLessThan(0.5, microtime(true) - $start);
    }

    #[Test]
    public function many_international_numbers_are_blanked_in_linear_time(): void
    {
        $content = str_repeat('+44 20 7946 0958 ', 3700);

        $start = microtime(true);
        $this->assertSame([], PhoneDetector::extractLocalPhoneNumbers($content));
        $this->assertLessThan(1.0, microtime(true) - $start);
    }

    #[Test]
    public function a_huge_run_of_digits_does_not_break_the_local_pattern(): void
    {
        $content = 'WA 0811-2506-6288 now. 0'.str_repeat('9', 100000);

        $this->assertSame(['0811-2506-6288'], PhoneDetector::extractLocalPhoneNumbers($content));
    }

    /**
     * @return iterable<string, array{string, array<string>}>
     */
    public static function cuedPhoneNumbers(): iterable
    {
        // A post that got through: the country code without its `+`, after the channel to use.
        yield 'country code without a plus' => [
            'Cara mengatasi lupa User ID / Username BRImo anda hubungi layanan WhatsApp BRi di 62815 993 3929 atau melialui Call Center BRI Life di 620815 993 3929 dilakukan secara mandiri',
            ['62815 993 3929', '620815 993 3929'],
        ];
        yield 'unbroken' => ['hubungi 6281599339290 sekarang', ['6281599339290']];
        yield 'dashed' => ['Call me on 1-234-567-8900', ['1-234-567-8900']];
        yield 'abbreviated number' => ['WhatsApp No. 62815 993 3929', ['62815 993 3929']];
        yield 'two abbreviations' => ['Tel. No. 44 20 7946 0958', ['44 20 7946 0958']];
        yield 'exclamation marks' => ['CALL NOW!!! 919876543210', ['919876543210']];
        yield 'dashed onto the phone word' => ['WA-62815 993 3929', ['62815 993 3929']];
        yield 'slashed onto the phone word' => ['WA/6281599339290', ['6281599339290']];
        yield 'full stop onto the phone word' => ['Tel.919876543210', ['919876543210']];
        yield 'markdown emphasis' => ['__WhatsApp__ 62815 993 3929', ['62815 993 3929']];
        yield 'a nearer phone word after a label' => ['Contact account support: WhatsApp 62815 993 3929', ['62815 993 3929']];
        yield 'dotted groups that are not an address' => ['WA 62.812.345.678', ['62.812.345.678']];
        yield 'more dotted groups than an address' => ['WhatsApp 33.6.12.34.56.78', ['33.6.12.34.56.78']];
        yield 'dashed groups that are not a date' => ['Phone: 44-20-7946-0958', ['44-20-7946-0958']];
        yield 'dotted' => ['WA 62.815.9933.929', ['62.815.9933.929']];
        yield 'after a colon' => ['Phone: 44 20 7946 0958', ['44 20 7946 0958']];
        yield 'any case' => ['WHATSAPP 919876543210', ['919876543210']];
        yield 'three words in between' => ['WhatsApp kami di nomor 6281599339290', ['6281599339290']];
        yield 'call us' => ['Call us 919876543210', ['919876543210']];
        yield 'tel with a full stop' => ['Tel. 44 20 7946 0958', ['44 20 7946 0958']];
        yield 'call centre' => ['Call centre: 919876543210', ['919876543210']];
        yield 'whats app spaced' => ['whats app 919876543210', ['919876543210']];
        yield 'followed by a word' => ['WA 919876543210 now', ['919876543210']];
        yield 'followed by a group glued to a word' => ['WA 62815 993 3929 24jam', ['62815 993 3929']];
        yield 'fullwidth digits' => ['WA ９１９８７６５４３２１０', ['９１９８７６５４３２１０']];
    }

    #[Test]
    #[DataProvider('cuedPhoneNumbers')]
    public function it_finds_numbers_without_a_prefix_after_a_phone_word(string $content, array $expected): void
    {
        $this->assertSame($expected, PhoneDetector::extractCuedPhoneNumbers($content));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notCuedPhoneNumbers(): iterable
    {
        yield 'no phone word' => ['Order 10012345678 never arrived'];
        yield 'phone word too far before' => ['WhatsApp extraordinarily disproportionate 10012345678'];
        // `call` is a verb in a support thread.
        yield 'call as a verb' => ['I tried to call the API but my order 10012345678 never arrived'];
        yield 'call, then a number' => ['Each call 10012345678 times'];
        yield 'too many words in between' => ['WhatsApp is great said my friend 10012345678'];
        yield 'a label in between' => ['Contact support about order 10012345678'];
        yield 'a ticket in between' => ['Contact us, ticket 10012345678'];
        yield 'a label before another word' => ['Contact support, order number 10012345678'];
        yield 'imei' => ['phone IMEI 356938035643809'];
        yield 'date and time' => ['Last contact: 2026-11-30 14:05'];
        yield 'day-first date and time' => ['Phone bought 30-11-2026 10:45'];
        yield 'ip address' => ['My phone at 192.168.178.120 cannot reach it'];
        yield 'ip address and port' => ['I tried to contact the server at 192.168.1.10:8080'];
        yield 'phone word in another sentence' => ['Call me. Order 10012345678 never arrived'];
        yield 'phone word in another paragraph' => ["WhatsApp me\n10012345678"];
        yield 'phone word in another sentence, full width' => ['WhatsApp。 1234567890 is my order'];
        yield 'phone word before a paragraph separator' => ["WhatsApp\u{2029}1234567890"];
        yield 'a plural label' => ['Contact us about orders 10012345678'];
        yield 'timestamp' => ['SMS webhook timestamp 1700000000000'];
        yield 'ipv6 address' => ['Contact the server at 2001:4860:4860::8888'];
        yield 'bengali trunk zero' => ['Phone ০১৭১২৩৪৫৬৭৮'];
        yield 'digits in between' => ['WhatsApp 2 friends 10012345678'];
        yield 'phone word inside another word' => ['Recall 10012345678 and swap 10012345678'];
        yield 'too short' => ['WA 62815 993'];
        yield 'too long' => ['WA 1234567890123456789'];
        yield 'single-digit groups' => ['WhatsApp 1 2 3 4 5 6 7 8 9 0'];
        yield 'glued to a word' => ['WA ID10012345678'];
        yield 'hashed id' => ['WhatsApp about #10012345678'];
        yield 'dashed id' => ['WhatsApp about INV-10012345678'];
        yield 'amount' => ['WhatsApp charges came to 1,234,567.89 this year'];
        // Numbers with a prefix or a trunk zero are the other extractors': counting them again would score them twice.
        yield 'international' => ['WhatsApp +62 815 993 3929'];
        yield 'international, spaced plus' => ['WhatsApp + 62 815 993 3929'];
        yield 'double zero prefix' => ['WhatsApp 00 62 815 993 3929'];
        yield 'local' => ['WhatsApp 0815 9933 9290'];
        yield 'local, after a bracket' => ['WhatsApp (0815) 9933 9290'];
    }

    #[Test]
    #[DataProvider('notCuedPhoneNumbers')]
    public function it_leaves_numbers_without_a_phone_word_alone(string $content): void
    {
        $this->assertSame([], PhoneDetector::extractCuedPhoneNumbers($content));
    }

    #[Test]
    public function many_phone_words_are_read_in_linear_time(): void
    {
        $content = str_repeat('WA call 12 ', 20000);

        $start = microtime(true);
        $this->assertSame([], PhoneDetector::extractCuedPhoneNumbers($content));
        $this->assertLessThan(0.5, microtime(true) - $start);
    }

    #[Test]
    public function a_huge_run_of_digits_does_not_break_the_cued_pattern(): void
    {
        $content = 'WA 62815 993 3929 now. WA 6'.str_repeat('9', 100000);

        $this->assertSame(['62815 993 3929'], PhoneDetector::extractCuedPhoneNumbers($content));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function maskedDigits(): iterable
    {
        yield 'capital O' => ['hubungi BCA O8577OOOO217 untuk', 'hubungi BCA 085770000217 untuk'];
        yield 'capital O, grouped' => ['melalui O857 7OOO O217 atau', 'melalui 0857 7000 0217 atau'];
        yield 'lower-case o and l' => ['+62 8l5 99o3 3929', '+62 815 9903 3929'];
        yield 'capital I' => ['Call +44 2O7 946 O9I8', 'Call +44 207 946 0918'];
        yield 'a group all in letters' => ['melalui 0857 OOOO 0217 atau', 'melalui 0857 0000 0217 atau'];
        yield 'a group all in letters, before a word starting with o' => ['Call 0857 OOOO 0217 or WhatsApp', 'Call 0857 0000 0217 or WhatsApp'];
        yield 'letters only counted where the real digits are enough' => ['Rooms 1O1 1O2 lOO', 'Rooms 101 102 lOO'];
        yield 'en dashes' => ["0857\u{2013}OOOO\u{2013}0217", "0857\u{2013}0000\u{2013}0217"];
        yield 'groups all in letters' => ['+62 8OO OOOO 1234', '+62 800 0000 1234'];
    }

    #[Test]
    #[DataProvider('maskedDigits')]
    public function it_reads_letters_written_for_digits_as_digits(string $content, string $expected): void
    {
        $this->assertSame($expected, PhoneDetector::unmaskDigits($content));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function wordsWithoutDigits(): iterable
    {
        yield 'words' => ['Oil, I and lOO are words'];
        yield 'a digit inside a word' => ['H2O and COVID19 and l33t'];
        yield 'mixed with other letters' => ['Order AB12O34'];
        yield 'a word among few digits' => ['Room 101 lOO and 12'];
        yield 'a single letter among digits' => ['Call 0812 3456 I said 7890'];
        yield 'a group glued to a word' => ['Call 0857 7000 Ollie'];
    }

    #[Test]
    #[DataProvider('wordsWithoutDigits')]
    public function it_leaves_words_alone(string $content): void
    {
        $this->assertSame($content, PhoneDetector::unmaskDigits($content));
    }

    #[Test]
    public function a_long_run_of_groups_is_read_in_linear_time(): void
    {
        $content = str_repeat('1 ', 30000).'x';

        $start = microtime(true);
        PhoneDetector::unmaskDigits($content);
        $this->assertLessThan(0.5, microtime(true) - $start);
    }
}
