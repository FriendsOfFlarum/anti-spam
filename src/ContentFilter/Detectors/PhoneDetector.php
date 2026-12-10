<?php

/*
 * This file is part of fof/anti-spam.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\AntiSpam\ContentFilter\Detectors;

use Flarum\User\User;
use FoF\AntiSpam\ContentFilter\AbstractDetector;
use FoF\AntiSpam\ContentFilter\SpamScore;

/**
 * Detects international phone numbers: a `+` or `00` prefix and 9 to 15 digits, or 10 to 15
 * digits without one shortly after a word such as "WhatsApp". Local ones, a trunk `0` and 10 to
 * 13 digits, when the admin turns them on.
 */
class PhoneDetector extends AbstractDetector
{
    /**
     * A `+` or `00` prefix, then digit groups joined by short runs of separators.
     *
     * Deliberately permissive: anything number-shaped after a prefix is a candidate, and
     * extractPhoneNumbers() decides. Every repetition is possessive, so a run of any length is
     * read once, without the backtracking that exhausts the regex engine's stack.
     *
     * - `+` may not follow a digit or another `+` (`3+4`, `c++`), but may follow a letter or a
     *   full stop: `call+91…` and `tel.+91…` are a spammer's spelling, not arithmetic.
     * - `00` may not follow a letter, digit or `_ + . : / # -`, which is how zero-padded IDs,
     *   times and paths are written (`INV-00123…`, `12:00 123…`, `/api/00123…`).
     * - A country code never begins with 0, which rules out every run of zeros in a large number.
     * - Digits are any script's, and spaces any width: spammers reach for fullwidth digits and
     *   no-break spaces to slip past an ASCII pattern. Combining marks and zero-width characters
     *   inside a group are skipped for the same reason.
     */
    protected const string PHONE_PATTERN = '~
        (?<prefix>
            (?<! [\p{N}+\x{FF0B}] ) [+\x{FF0B}] \p{Zs}?+ \(?+
          | (?<! [\p{L}\p{N}_+\x{FF0B}.:/\#\-] ) 00 \p{Zs}?+
        )
        (?! ZERO ) (?= \p{Nd} )
        (?<body> GROUP (?: SEPARATOR{1,4}+ GROUP )*+ )
    ~xu';

    /**
     * One run of digits, with any marks or zero-width characters hidden inside it.
     */
    protected const string GROUP = '(?: \p{Nd} [\p{M}\x{200B}-\x{200D}\x{2060}\x{FEFF}]*+ )++';

    /**
     * A colon, unless it reads as a clock time: one or two digits standing on their own, then two
     * more. So `GMT+1 18:30` does not join a number, but `+62815:12:34:929` does, as a group
     * inside a chain of colons is not an hour, nor is one with a mark or zero-width character
     * hidden before it. Never two colons, which IPv6 compresses with.
     */
    protected const string SEPARATOR = '(?:
        [\p{Zs}\-\p{Pd}.()]
      | (?<! : ) : (?! : ) (?<! (?<![\p{Nd}\p{M}\x{200B}-\x{200D}\x{2060}\x{FEFF}:]) \p{Nd} : | (?<![\p{Nd}\p{M}\x{200B}-\x{200D}\x{2060}\x{FEFF}:]) \p{Nd}{2} : )
      | (?<! : ) : (?! : | \p{Zs}?+ (?: \p{Nd} [\p{M}\x{200B}-\x{200D}\x{2060}\x{FEFF}]*+ ){2} (?! \p{Nd} ) )
    )';

    protected const int MIN_DIGITS = 9;

    /**
     * The E.164 maximum. Anything longer is a hash or an identifier, not a number anyone can ring.
     */
    protected const int MAX_DIGITS = 15;

    /**
     * More single-digit groups than this is a list or a diff line (`+ 1 2 3 4 …`), not a number.
     * A real one has at most a one-digit country code and a bracketed trunk zero.
     */
    protected const int MAX_SINGLE_DIGIT_GROUPS = 2;

    /**
     * A zero in any script whose digits `\p{Nd}` accepts, for the trunk prefix every local number
     * starts with and no country code does: spammers reach for other scripts to slip past an
     * ASCII pattern.
     */
    protected const string ZERO = '[0\x{FF10}\x{0660}\x{06F0}\x{07C0}\x{0966}\x{09E6}\x{0A66}\x{0AE6}\x{0B66}\x{0BE6}\x{0C66}\x{0CE6}\x{0D66}\x{0DE6}\x{0E50}\x{0ED0}\x{0F20}\x{1040}\x{1090}\x{17E0}\x{1810}]';

    /**
     * A number written for callers inside one country: the trunk `0`, then digit groups joined
     * by short runs of separators, the first group optionally bracketed (`(021) 5555 1234`).
     *
     * The same characters as the international pattern's `00` may not come before it, for the
     * same reason, and neither may `,` (`3,0811…` is a decimal), `=` (`?ref=0811…`) or `(`, which
     * only a candidate starting at the bracket may have (`Invoice:(0811…)`).
     *
     * A letter, digit or `_` straight after the last group is captured as `glued`, not refused
     * here: a check that could fail after the run would make the engine read the rest of it
     * again from every later `0`, which is quadratic in a crafted post. trimToLocalNumber() drops
     * the glued group instead (`08123456789AB` is a reference, `… 24h` is not part of a number).
     * Likewise a colon after groups joined by colons, which makes them part of an IPv6 address
     * (`0123:45:6789::`, `0123:45:6789:abcd::`).
     */
    protected const string LOCAL_PATTERN = '~
        (?<! [\p{L}\p{N}_+\x{FF0B}.,:=/\#\-(] )
        (?<body>
            (?: \( (?= ZERO ) )?+
            ZERO (?! ZERO ) (?= \p{Nd} )
            GROUP (?: SEPARATOR{1,3}+ GROUP )*+
        )
        (?<ipv6> : )?+
        (?<glued> [\p{L}\p{N}_] )?+
    ~xu';

    /**
     * The shortest local number counted. Ten digits with the trunk zero is the shortest mobile
     * number in the countries that write them this way; anything shorter is more often a date,
     * a code or an amount.
     */
    protected const int MIN_LOCAL_DIGITS = 10;

    /**
     * E.164's fifteen, less a country code of at least two digits.
     */
    protected const int MAX_LOCAL_DIGITS = 13;

    /**
     * A word that says a phone number follows, so one without a `+` or `00` can be counted.
     * Only ways to ring or message someone: `number` or `ID` would cue every reference number in
     * a support thread, and `call` alone is a verb there too (`call the API`).
     */
    protected const string CUE = '
        whats \p{Zs}?+ app | wa | wasap | phone | telephone | tel | telp | telpon | telepon
        | call \p{Zs}++ (?: center | centre | me | us | now ) | call \p{Zs}?+ (?: center | centre )
        | hp | hotline | helpline | hubungi | sms | viber | contact | cs
        | llámanos | teléfono | telefone | ligue | contacto
    ';

    protected const int MAX_CUE_GAP = 30;

    protected const int MAX_CUE_WORDS = 3;

    /**
     * Matched with or without a plural `s`.
     */
    protected const array NUMBER_LABELS = [
        'order', 'invoice', 'ticket', 'ref', 'reference', 'id', 'issue', 'case', 'account', 'acct',
        'transaction', 'tracking', 'serial', 'version', 'pr', 'build', 'imei', 'sku', 'model',
        'timestamp',
    ];

    /**
     * A number after a phone word, without a prefix.
     *
     * The lookahead bounds the gap, which holds no digit, so the number starts where the
     * possessive gap ends: each phone word costs at most the gap and one number, never a rescan.
     * A full stop ends the sentence unless it ends an abbreviation (`Tel.`, `No.`). `- / .` are
     * refused before the number only after a word, which matchCued() checks: `WA-62…` is a
     * spammer's spelling, `INV-1001…` an ID.
     */
    protected const string CUED_PATTERN = '~
        (?<! [\p{L}\p{N}] ) (?: CUE ) (?! [\p{L}\p{N}] )
        (?= [^\p{N}+\x{FF0B}]{0,MAX_CUE_GAP}+ \p{Nd} )
        (?<gap>
            (?: \. (?<= (?<![\p{L}\p{M}]) tel \. | (?<![\p{L}\p{M}]) telp \. ) | [!?]++ | [\-/:] )?+
            (?: GAP_SEPARATOR*+ [\p{L}\p{M}]++ ABBREVIATION?+ ){0,MAX_CUE_WORDS}+ GAP_SEPARATOR*+
        )
        (?<! [\p{L}\p{M}_\x{FF0B},=\#] )
        (?! ZERO ) (?= \p{Nd} )
        (?<body> GROUP (?: CUED_SEPARATOR{1,4}+ GROUP )*+ )
        (?<glued> [\p{L}\p{N}_] )?+
    ~xiu';

    protected const string ABBREVIATION = '(?: \. (?<= (?<![\p{L}\p{M}]) no \. | (?<![\p{L}\p{M}]) nr \. | (?<![\p{L}\p{M}]) tel \. | (?<![\p{L}\p{M}]) telp \. ) )';

    protected const string GAP_SEPARATOR = '[^\p{L}\p{M}\p{N}+\x{FF0B}\n\r.!?\x{3002}\x{FF0E}\x{FF01}\x{FF1F}\x{2028}\x{2029}]';

    /**
     * No colon: after a phone word it joins IPv6 groups and an address to its port.
     */
    protected const string CUED_SEPARATOR = '[\p{Zs}\-\p{Pd}.()]';

    /**
     * Shapes a number after a phone word can have without being one: a date, with or without a
     * time after it, and an IPv4 address.
     */
    protected const array NOT_PHONE_SHAPES = [
        '~^(?:19|20)\d\d([\-./])(?:0?[1-9]|1[0-2])\1(?:0?[1-9]|[12]\d|3[01])(?![\-./]?\d)~',
        '~^(?:[0-2]?\d|3[01])([\-./])(?:[0-2]?\d|3[01])\1(?:19|20)\d\d(?![\-./]?\d)~',
        '~^(?:(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.){3}(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)(?![.\d])~',
    ];

    /**
     * A number without a prefix has to be long enough to carry its country code.
     */
    protected const int MIN_CUED_DIGITS = 10;

    /**
     * Real digits a run of groups needs before a group of letters in it is read as digits.
     */
    protected const int MIN_UNMASK_DIGITS = 6;

    /**
     * Reads `O o I l` as the digits they imitate, in a group with a real digit (`O8577OOOO217`)
     * and in a group of two or more of them among digit groups (`0857 OOOO 0217`). One ASCII
     * byte for another: the extractors compare offsets across the two stripped forms.
     *
     * Each run of groups is matched once and its ends checked here, not by a lookahead that
     * would make the engine read the rest of the run again from every later group.
     */
    public static function unmaskDigits(string $content): string
    {
        $result = preg_replace_callback(
            '~(?<![\p{L}\p{M}\p{N}_])[\p{Nd}OoIl]++(?:[\p{Zs}\p{Pd}.][\p{Nd}OoIl]++)*+~u',
            function (array $match) use ($content) {
                [$run, $offset] = $match[0];

                // A last group glued to a word is part of the word (`0217 or`).
                if (preg_match('~^[\p{L}\p{M}\p{N}_]~u', substr($content, $offset + strlen($run), 4))) {
                    $run = preg_replace('~[\p{Zs}\p{Pd}.]?+[\p{Nd}OoIl]++$~u', '', $run) ?? $run;
                }

                $digits = preg_match_all('~\p{Nd}~u', $run);
                $unmasked = preg_replace_callback(
                    '~[\p{Nd}OoIl]++~u',
                    fn (array $group) => preg_match('~\p{Nd}~u', $group[0]) || ($digits >= self::MIN_UNMASK_DIGITS && strlen($group[0]) >= 2)
                        ? strtr($group[0], 'OoIl', '0011')
                        : $group[0],
                    $run
                );

                return $unmasked.substr($match[0][0], strlen($run));
            },
            $content,
            flags: PREG_OFFSET_CAPTURE
        );

        if ($result === null) {
            throw new \RuntimeException('Phone number pattern failed: '.preg_last_error_msg());
        }

        return $result;
    }

    /**
     * Extract every phone number from content that has already had its formatting stripped.
     *
     * @return array<string> The matched numbers, in the order they appear.
     */
    public static function extractPhoneNumbers(string $content): array
    {
        return array_column(self::matchInternational($content), 0);
    }

    /**
     * Every international number with its byte offset in the content.
     *
     * @return array<array{0: string, 1: int}>
     */
    protected static function matchInternational(string $content): array
    {
        $pattern = str_replace(['GROUP', 'SEPARATOR', 'ZERO'], [self::GROUP, self::SEPARATOR, self::ZERO], self::PHONE_PATTERN);

        if (preg_match_all($pattern, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            throw new \RuntimeException('Phone number pattern failed: '.preg_last_error_msg());
        }

        $numbers = [];

        foreach ($matches as $match) {
            $number = self::trimToNumber($match['prefix'][0], $match['body'][0]);

            if ($number !== null) {
                $numbers[] = [$number, $match['prefix'][1]];
            }
        }

        return $numbers;
    }

    /**
     * Extract every local-format phone number (`0811-2506-6288`, `020 7946 0958`) from content
     * that has already had its formatting stripped.
     *
     * Every international number, and every one after a phone word, is blanked first, so
     * `+62 0811-2506-6288` and `WA 62 0811-2506-6288` are one number each and not a local one as
     * well. Only what was accepted as one: a candidate rejected as too long would otherwise take
     * the local number after it down with it.
     *
     * @param string|null $lines The same content with its paragraph breaks kept, as
     *                           extractCuedPhoneNumbers() reads it. Its matches blank bytes of
     *                           $content, so the two must line up byte for byte, as both forms
     *                           of AbstractDetector::stripFormatting() do.
     * @return array<string> The matched numbers, in the order they appear.
     */
    public static function extractLocalPhoneNumbers(string $content, ?string $lines = null): array
    {
        $found = array_merge(self::matchInternational($content), self::matchCued($lines ?? $content));
        usort($found, fn (array $a, array $b) => $a[1] <=> $b[1]);

        $masked = '';
        $from = 0;

        foreach ($found as [$number, $offset]) {
            if ($offset < $from) {
                continue;
            }

            $masked .= substr($content, $from, $offset - $from).str_repeat(' ', strlen($number));
            $from = $offset + strlen($number);
        }

        $content = $masked.substr($content, $from);

        $pattern = str_replace(['GROUP', 'ZERO', 'SEPARATOR'], [self::GROUP, self::ZERO, self::SEPARATOR], self::LOCAL_PATTERN);

        if (preg_match_all($pattern, $content, $matches, PREG_SET_ORDER) === false) {
            throw new \RuntimeException('Phone number pattern failed: '.preg_last_error_msg());
        }

        $numbers = [];

        foreach ($matches as $match) {
            if (($match['ipv6'] ?? '') !== '' && str_contains($match['body'], ':')) {
                continue;
            }

            $number = self::trimToLocalNumber($match['body'], ($match['glued'] ?? '') !== '');

            if ($number !== null) {
                $numbers[] = $number;
            }
        }

        return $numbers;
    }

    /**
     * Extract every number written without a `+` or `00` shortly after a phone word
     * (`WhatsApp BRI di 62815 993 3929`) from content that has already had its formatting
     * stripped, with its paragraph breaks kept: a phone word does not reach into the next one.
     *
     * @return array<string> The matched numbers, in the order they appear.
     */
    public static function extractCuedPhoneNumbers(string $content): array
    {
        return array_column(self::matchCued($content), 0);
    }

    /**
     * Every number after a phone word with its byte offset in the content.
     *
     * @return array<array{0: string, 1: int}>
     */
    protected static function matchCued(string $content): array
    {
        $pattern = strtr(self::CUED_PATTERN, [
            'CUE' => self::CUE,
            'ABBREVIATION' => self::ABBREVIATION,
            'CUED_SEPARATOR' => self::CUED_SEPARATOR,
            'MAX_CUE_GAP' => (string) self::MAX_CUE_GAP,
            'MAX_CUE_WORDS' => (string) self::MAX_CUE_WORDS,
            'GAP_SEPARATOR' => self::GAP_SEPARATOR,
            'GROUP' => self::GROUP,
            'ZERO' => self::ZERO,
            'SEPARATOR' => self::SEPARATOR,
        ]);

        if (preg_match_all($pattern, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            throw new \RuntimeException('Phone number pattern failed: '.preg_last_error_msg());
        }

        $numbers = [];

        $cue = '~(?<! [\p{L}\p{N}] ) (?: '.self::CUE.' ) (?! [\p{L}\p{N}] )~xiu';

        foreach ($matches as $match) {
            $gap = $match['gap'][0];

            if (preg_match('~[\p{L}\p{M}\p{N}_][\-/\p{Pd}]$~u', $gap)) {
                continue;
            }

            // Only the words after the nearest phone word: `Contact account support: WhatsApp 62…`.
            if (preg_match_all($cue, $gap, $cues, PREG_OFFSET_CAPTURE)) {
                $last = end($cues[0]);
                $gap = substr($gap, $last[1] + strlen($last[0]));
            }

            preg_match_all('~[\p{L}\p{M}]++~u', $gap, $words);

            foreach ($words[0] as $word) {
                $word = mb_strtolower($word);

                if (in_array($word, self::NUMBER_LABELS, true) || (str_ends_with($word, 's') && in_array(substr($word, 0, -1), self::NUMBER_LABELS, true))) {
                    continue 2;
                }
            }

            $glued = ($match['glued'][0] ?? '') !== '';
            $number = self::trimToNumber('', $match['body'][0], self::MIN_CUED_DIGITS, $glued);

            if ($number === null) {
                continue;
            }

            foreach (self::NOT_PHONE_SHAPES as $shape) {
                if (preg_match($shape, $number)) {
                    continue 2;
                }
            }

            $numbers[] = [$number, $match['body'][1]];
        }

        return $numbers;
    }

    /**
     * Keep the leading groups that fit in a local number, or reject the candidate.
     *
     * Without a country code there is less to go on, so the shape has to look like a number:
     * - the area or operator code with its trunk zero is three to five digits (`020`, `0811`,
     *   `07700`), which is what tells it apart from a day-first date (`01-02-2024 10:00`);
     * - except that five pairs (`01 23 45 67 89`) is how France writes its numbers;
     * - or the whole number is one unbroken run (`081125066288`);
     * - no group is a single digit, and four short dotted groups are an IP address.
     *
     * A last group glued to a word is not part of the number and is dropped first.
     */
    protected static function trimToLocalNumber(string $body, bool $glued = false): ?string
    {
        preg_match_all('~'.self::GROUP.'~xu', $body, $groups, PREG_OFFSET_CAPTURE);

        if ($glued) {
            array_pop($groups[0]);
        }

        $digits = 0;
        $counts = [];
        $end = 0;

        foreach ($groups[0] as [$group, $offset]) {
            $count = (int) preg_match_all('~\p{Nd}~u', $group);

            if ($digits + $count > self::MAX_LOCAL_DIGITS) {
                break;
            }

            $digits += $count;
            $counts[] = $count;
            $end = $offset + strlen($group);
        }

        if ($digits < self::MIN_LOCAL_DIGITS || min($counts) < 2) {
            return null;
        }

        $number = substr($body, 0, $end);

        if (count($counts) > 1) {
            $pairs = $counts === [2, 2, 2, 2, 2];

            if (! $pairs && ($counts[0] < 3 || $counts[0] > 5)) {
                return null;
            }

            if (preg_match('~^\p{Nd}{1,3}(?:\.\p{Nd}{1,3}){3}$~u', $number)) {
                return null;
            }
        }

        return $number;
    }

    /**
     * Keep the leading groups that fit in a phone number, or reject the candidate.
     *
     * Trailing groups past the E.164 limit are dropped rather than sinking the match: `+91…
     * 2024` and two numbers in a row would otherwise both escape. A single group that is too
     * long on its own is a hash or an identifier. A last group glued to a word is dropped first.
     */
    protected static function trimToNumber(string $prefix, string $body, int $minDigits = self::MIN_DIGITS, bool $glued = false): ?string
    {
        preg_match_all('~'.self::GROUP.'~xu', $body, $groups, PREG_OFFSET_CAPTURE);

        if ($glued) {
            array_pop($groups[0]);
        }

        $digits = 0;
        $singles = 0;
        $end = 0;

        foreach ($groups[0] as [$group, $offset]) {
            $count = (int) preg_match_all('~\p{Nd}~u', $group);

            if ($digits + $count > self::MAX_DIGITS) {
                break;
            }

            $digits += $count;
            $singles += $count === 1 ? 1 : 0;
            $end = $offset + strlen($group);
        }

        if ($digits < $minDigits || $singles > self::MAX_SINGLE_DIGIT_GROUPS) {
            return null;
        }

        return $prefix.substr($body, 0, $end);
    }

    public function analyze(string $content, User $user, array $context = []): SpamScore
    {
        // Skip if detector is disabled
        if (! $this->isEnabled()) {
            return new SpamScore();
        }

        // Skip if this setting is disabled
        if (! $this->config->get('detect_phones')) {
            return new SpamScore();
        }

        // Only check fresh users
        if (! $this->shouldMonitorUser($user)) {
            return new SpamScore();
        }

        // Strip formatting but preserve numbers
        $cleanContent = self::unmaskDigits($this->stripFormatting($content));
        $lines = self::unmaskDigits($this->stripFormatting($content, keepLineBreaks: true));

        $international = self::matchInternational($cleanContent);

        // The same digits can be read both ways, as the two forms break lines differently.
        $cued = array_filter(self::matchCued($lines), function (array $cued) use ($international) {
            foreach ($international as [$number, $offset]) {
                if ($cued[1] < $offset + strlen($number) && $offset < $cued[1] + strlen($cued[0])) {
                    return false;
                }
            }

            return true;
        });

        $phoneNumbers = array_merge(array_column($international, 0), array_column($cued, 0));

        if ($this->config->get('detect_local_phones')) {
            $phoneNumbers = array_merge($phoneNumbers, self::extractLocalPhoneNumbers($cleanContent, $lines));
        }
        $count = count($phoneNumbers);

        if ($count === 0) {
            return new SpamScore();
        }

        // Found phone numbers - calculate score based on count
        // Each phone number adds to the score
        $score = min(80, $count * 50); // 50 points per phone, cap at 80

        $reasons = [];
        $phoneNumbers = array_unique($phoneNumbers);

        if ($count === 1) {
            $reasons[] = 'Contains a phone number';
        } else {
            $reasons[] = "Contains {$count} phone numbers";
        }

        return new SpamScore(
            score: $score,
            reasons: $reasons,
            evidence: [self::listMatches($phoneNumbers)],
            metadata: [
                'detector' => 'phone',
                'count' => $count,
                'phones' => array_values($phoneNumbers),
            ]
        );
    }

    public function getName(): string
    {
        return 'Phone Number Detector';
    }

    public function getDescription(): string
    {
        return 'Detects international phone numbers in content (format: +/00 followed by 9 to 15 digits, or 10 to 15 digits without one shortly after a word such as WhatsApp), and optionally local ones (a leading 0 and 10 to 13 digits)';
    }
}
