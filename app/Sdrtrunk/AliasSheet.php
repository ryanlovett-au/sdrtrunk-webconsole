<?php

namespace App\Sdrtrunk;

/**
 * The aliases of sdrtrunk as rows of text, for the talkgroup editor, and back. The columns and the values they take
 * are those of the alias sheet of sdrtrunk's desktop console (AliasSheetValues there).
 *
 * A row only covers some of an alias: the identifiers and actions it has no column for, such as radio ids, are kept
 * as they are.
 *
 * @phpstan-type Row array{id: int|null, list: string, group: string, name: string, protocol: string, talkgroup: string, color: string, icon: string, listen: string, record: string, stream: string, locked: list<string>}
 */
class AliasSheet
{
    public const array COLUMNS = ['list', 'group', 'name', 'protocol', 'talkgroup', 'color', 'icon', 'listen', 'record', 'stream'];

    /** Talkgroup protocols, by sdrtrunk's name, with the label it shows */
    public const array PROTOCOLS = [
        'AM' => 'AM', 'APCO25' => 'APCO-25', 'DMR' => 'DMR', 'DPMR' => 'dPMR', 'EDACS' => 'EDACS', 'FLEETSYNC' => 'Fleetsync',
        'LTR' => 'LTR', 'LTR_NET' => 'LTR-Net', 'MOTOROLA_TYPE_II' => 'Motorola Type II', 'MPT1327' => 'MPT-1327',
        'NBFM' => 'NBFM', 'NXDN' => 'NXDN', 'PASSPORT' => 'Passport', 'TETRA' => 'TETRA', 'YSF' => 'YSF',
    ];

    public const string LISTEN_DEFAULT = 'Default';

    public const string LISTEN_DO_NOT_MONITOR = 'Do not monitor';

    public const string LISTEN_PRIORITY = 'Priority ';

    public const string YES = 'Yes';

    public const string NO = 'No';

    public const string STREAM_SEPARATOR = '; ';

    private const int DO_NOT_MONITOR = -1;

    private const int DEFAULT_PRIORITY = 100;

    /** Identifiers that the protocol and talkgroup columns stand for */
    private const array TALKGROUP_TYPES = ['talkgroup', 'talkgroupRange'];

    /** Other identifiers that name talkgroups, which these columns can't show */
    private const array OTHER_TALKGROUP_TYPES = ['dmrTimeslotTalkgroup', 'nxdnTypeDTalkgroup', 'nxdnTypeDTalkgroupRange', 'p25FullyQualifiedTalkgroup', 'tetraTalkgroup', 'talkgroupID'];

    /**
     * An alias as sdrtrunk sends it, as a row.
     *
     * @param  array<string, mixed>  $alias
     * @return Row
     */
    public static function row(array $alias): array
    {
        $ids = self::ids($alias);
        $talkgroups = self::ofType($ids, self::TALKGROUP_TYPES);
        $protocols = array_unique(array_map(fn (array $id): string => (string) ($id['protocol'] ?? ''), $talkgroups));
        $shown = self::ofType($ids, self::OTHER_TALKGROUP_TYPES) === [] && count($protocols) <= 1;
        $priority = self::ofType($ids, ['priority'])[0]['priority'] ?? self::DEFAULT_PRIORITY;
        $color = strtolower((string) ($alias['color'] ?? ''));

        return [
            'id' => (int) $alias['id'],
            'list' => (string) ($alias['list'] ?? ''),
            'group' => (string) ($alias['group'] ?? ''),
            'name' => (string) ($alias['name'] ?? ''),
            'protocol' => $shown ? (self::PROTOCOLS[$protocols[0] ?? ''] ?? (string) ($protocols[0] ?? '')) : '',
            'talkgroup' => $shown ? self::formatTalkgroups($talkgroups) : (new Alias(0, '', '', null, null, null, self::ofType($ids, [...self::TALKGROUP_TYPES, ...self::OTHER_TALKGROUP_TYPES])))->numbers(),
            // sdrtrunk stores no colour as black
            'color' => $color === '#000000' ? '' : $color,
            'icon' => (string) ($alias['iconName'] ?? ''),
            'listen' => self::formatListen(is_numeric($priority) ? (int) $priority : self::DEFAULT_PRIORITY),
            'record' => self::ofType($ids, ['record']) !== [] ? self::YES : self::NO,
            'stream' => implode(self::STREAM_SEPARATOR, array_map(fn (array $id): string => (string) ($id['channel'] ?? ''), self::ofType($ids, ['broadcastChannel']))),
            'locked' => $shown ? [] : ['protocol', 'talkgroup'],
        ];
    }

    /**
     * What is wrong with a value, if anything.
     */
    public static function problem(string $column, string $value, string $protocol = ''): ?string
    {
        return match ($column) {
            'name' => trim($value) === '' ? self::text('A name is required.') : null,
            'list' => trim($value) === '' ? self::text('An alias list is required.') : null,
            'protocol' => trim($value) !== '' && self::parseProtocol($value) === null ? self::text('“:value” is not a talkgroup protocol.', ['value' => $value]) : null,
            'talkgroup' => self::parseTalkgroups($value) === null
                ? self::text('Use talkgroup numbers or ranges, for example “101, 200-299”.')
                : (trim($value) !== '' && trim($protocol) === '' ? self::text('Choose the protocol of the talkgroup.') : null),
            'color' => trim($value) !== '' && preg_match('/^#?[0-9a-f]{6}$/i', trim($value)) !== 1 ? self::text('Use a colour such as #ff8800.') : null,
            'listen' => self::parseListen($value) === null ? self::text('Use Default, Do not monitor or Priority 1 to 99.') : null,
            'record' => self::parseYesNo($value) === null ? self::text('Use Yes or No.') : null,
            default => null,
        };
    }

    /**
     * The changes to an alias, as a JSON merge patch for sdrtrunk, or a whole alias when there is none yet.
     *
     * @param  array<string, string>  $values  the columns that changed, by column
     * @param  array<string, mixed>|null  $alias  as sdrtrunk has it now
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException when a value is not valid
     */
    public static function changes(array $values, ?array $alias = null): array
    {
        $current = $alias !== null ? self::row($alias) : self::blank();
        $values = array_intersect_key($values, array_flip(self::COLUMNS)) + ($alias === null ? ['name' => '', 'list' => ''] : []);
        $row = [];

        foreach (self::COLUMNS as $column) {
            $row[$column] = array_key_exists($column, $values) ? trim($values[$column]) : $current[$column];
        }

        foreach (array_keys($values) as $column) {
            $problem = in_array($column, $current['locked'], true)
                ? self::text('The talkgroups of this alias can’t be changed here.')
                : self::problem($column, $row[$column], $row['protocol']);

            if ($problem !== null) {
                throw new \InvalidArgumentException($problem);
            }
        }

        $patch = [];

        foreach (['name' => 'name', 'list' => 'list', 'group' => 'group', 'icon' => 'iconName'] as $column => $field) {
            if (array_key_exists($column, $values)) {
                $patch[$field] = $row[$column] === '' && $column !== 'name' && $column !== 'list' ? null : $row[$column];
            }
        }

        if (array_key_exists('color', $values)) {
            $patch['color'] = $row['color'] === '' ? '#000000' : '#'.strtolower(ltrim($row['color'], '#'));
        }

        if (array_intersect_key($values, array_flip(['protocol', 'talkgroup', 'listen', 'record', 'stream'])) !== [] || $alias === null) {
            $patch['ids'] = self::newIds($alias !== null ? self::ids($alias) : [], $row, $current['locked'] === []);
        }

        return $alias === null ? $patch + ['group' => null, 'iconName' => null, 'color' => '#000000', 'actions' => []] : $patch;
    }

    public static function formatListen(int $priority): string
    {
        return match (true) {
            $priority === self::DO_NOT_MONITOR => self::LISTEN_DO_NOT_MONITOR,
            $priority >= 1 && $priority < self::DEFAULT_PRIORITY => self::LISTEN_PRIORITY.$priority,
            default => self::LISTEN_DEFAULT,
        };
    }

    public static function parseListen(string $text): ?int
    {
        $normalized = self::normalize($text);

        return match (true) {
            trim($text) === '-1', in_array($normalized, ['donotmonitor', 'dontmonitor', 'mute', 'muted', 'off', 'no', 'none'], true) => self::DO_NOT_MONITOR,
            in_array($normalized, ['', 'default', 'yes', 'on'], true) => self::DEFAULT_PRIORITY,
            preg_match('/^(?:priority|p)?(\d+)$/', $normalized, $match) === 1 => ((int) $match[1] >= 1 && (int) $match[1] <= self::DEFAULT_PRIORITY) ? (int) $match[1] : null,
            default => null,
        };
    }

    public static function parseYesNo(string $text): ?bool
    {
        $normalized = self::normalize($text);

        return match (true) {
            in_array($normalized, ['yes', 'y', 'true', '1', 'x', 'on', 'record', '✓'], true) => true,
            in_array($normalized, ['', 'no', 'n', 'false', '0', 'off'], true) => false,
            default => null,
        };
    }

    /**
     * sdrtrunk's name for a protocol, from its label, its name or a common way of writing it.
     */
    public static function parseProtocol(string $text): ?string
    {
        $normalized = self::normalize($text);

        if (in_array($normalized, ['p25', 'p25p1', 'p25p2', 'p25phase1', 'p25phase2', 'apco25p2', 'apco25phase2', 'apco25phase1'], true)) {
            return 'APCO25';
        }

        foreach (self::PROTOCOLS as $name => $label) {
            if ($normalized === self::normalize($name) || $normalized === self::normalize($label)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Talkgroup numbers and ranges, for example "101, 200-299".
     *
     * @return list<array{int, int}>|null the first and last number of each, or null when the text is not valid
     */
    public static function parseTalkgroups(string $text): ?array
    {
        $talkgroups = [];

        foreach (preg_split('/[,;]/', $text) ?: [] as $part) {
            $part = trim($part);

            if ($part === '') {
                continue;
            }

            if (preg_match('/^(\d{1,9})\s*(?:[-–]\s*(\d{1,9}))?$/u', $part, $match) !== 1) {
                return null;
            }

            $first = (int) $match[1];
            $last = isset($match[2]) ? (int) $match[2] : $first;

            if ($last < $first) {
                return null;
            }

            $talkgroups[] = [$first, $last];
        }

        return $talkgroups;
    }

    /**
     * @param  list<array<string, mixed>>  $talkgroups
     */
    private static function formatTalkgroups(array $talkgroups): string
    {
        return implode(', ', array_map(
            fn (array $id): string => ($id['type'] ?? null) === 'talkgroupRange' ? ($id['min'] ?? '?').'-'.($id['max'] ?? '?') : (string) ($id['value'] ?? '?'),
            $talkgroups,
        ));
    }

    /**
     * The identifiers of an alias with those of the columns replaced.
     *
     * @param  list<array<string, mixed>>  $ids
     * @param  array<string, string>  $row
     * @return list<array<string, mixed>>
     */
    private static function newIds(array $ids, array $row, bool $talkgroupsShown): array
    {
        $replaced = [...($talkgroupsShown ? self::TALKGROUP_TYPES : []), 'priority', 'record', 'broadcastChannel'];
        $kept = array_values(array_filter($ids, fn (array $id): bool => ! in_array($id['type'] ?? null, $replaced, true)));

        if ($talkgroupsShown) {
            $protocol = self::parseProtocol($row['protocol']);

            foreach (self::parseTalkgroups($row['talkgroup']) ?? [] as [$first, $last]) {
                $kept[] = $first === $last
                    ? ['type' => 'talkgroup', 'protocol' => $protocol, 'value' => $first]
                    : ['type' => 'talkgroupRange', 'protocol' => $protocol, 'min' => $first, 'max' => $last];
            }
        }

        $priority = self::parseListen($row['listen']) ?? self::DEFAULT_PRIORITY;

        if ($priority !== self::DEFAULT_PRIORITY) {
            $kept[] = ['type' => 'priority', 'priority' => $priority];
        }

        if (self::parseYesNo($row['record']) === true) {
            $kept[] = ['type' => 'record'];
        }

        foreach (array_unique(array_filter(array_map(trim(...), explode(';', $row['stream'])))) as $channel) {
            $kept[] = ['type' => 'broadcastChannel', 'channel' => $channel];
        }

        return $kept;
    }

    /**
     * @param  array<string, mixed>  $alias
     * @return list<array<string, mixed>>
     */
    private static function ids(array $alias): array
    {
        return array_values(array_filter(is_array($alias['ids'] ?? null) ? $alias['ids'] : [], is_array(...)));
    }

    /**
     * @param  list<array<string, mixed>>  $ids
     * @param  list<string>  $types
     * @return list<array<string, mixed>>
     */
    private static function ofType(array $ids, array $types): array
    {
        return array_values(array_filter($ids, fn (array $id): bool => in_array($id['type'] ?? null, $types, true)));
    }

    /**
     * A new alias, before anything was typed into it.
     *
     * @return Row
     */
    private static function blank(): array
    {
        return [
            'id' => null, 'list' => '', 'group' => '', 'name' => '', 'protocol' => '', 'talkgroup' => '', 'color' => '', 'icon' => '',
            'listen' => self::LISTEN_DEFAULT, 'record' => self::NO, 'stream' => '', 'locked' => [],
        ];
    }

    /**
     * A message in the language of the app.
     *
     * @param  array<string, string>  $replace
     */
    private static function text(string $message, array $replace = []): string
    {
        $translated = __($message, $replace);

        return is_string($translated) ? $translated : $message;
    }

    private static function normalize(string $text): string
    {
        return str_replace([' ', '-', '_'], '', mb_strtolower(trim($text)));
    }
}
