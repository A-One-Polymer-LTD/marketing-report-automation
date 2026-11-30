<?php
declare(strict_types=1);

final class Validator
{
    /**
     * What each field is called on screen.
     *
     * A message reading "planned_date is required." names a database
     * column, which tells the person holding the form nothing about
     * which box to fill in. The label has to match what they are
     * actually looking at.
     */
    private const LABELS = [
        'activity_type_id' => 'Activity head',
        'asset_type_id'    => 'Asset type',
        'planned_date'     => 'Planned date',
        'due_date'         => 'Due date',
        'executed_date'    => 'Execution date',
        'install_date'     => 'Install date',
        'division_id'      => 'Region or division',
        'territory_id'     => 'Territory',
        'trade_partner_id' => 'Dealer or retailer',
        'budget_head_id'   => 'Budget head',
        'plan_year'        => 'Plan year',
        'month_no'         => 'Month',
        'period_start'     => 'Period start',
        'gift_item_id'     => 'Gift item',
        'move_type'        => 'Movement type',
        'quantity'         => 'Quantity',
        'moved_on'         => 'Date',
        'design_for'       => 'Design for',
        'needed_by'        => 'Needed by',
        'name'             => 'Name',
        'title'            => 'Title',
        'code'             => 'Code',
        'status'           => 'Status',
    ];

    public static function label(string $field): string
    {
        return self::LABELS[$field] ?? ucfirst(str_replace('_', ' ', $field));
    }

    public static function required(array $data, array $fields): void
    {
        foreach ($fields as $field) {
            if (!array_key_exists($field, $data) || $data[$field] === '' || $data[$field] === null) {
                throw new InvalidArgumentException(self::label($field) . ' is required.');
            }
        }
    }

    /**
     * Money and quantities here are decimal, unlike the inventory system
     * where stock is whole units only. A seminar has 47 attendees; a POSM
     * drop has 64,940 units; a media buy is BDT 2,760,000.55.
     */
    public static function amount(mixed $value, string $name = 'Amount'): float
    {
        if (!is_numeric($value)) {
            throw new InvalidArgumentException("$name must be numeric.");
        }

        $number = (float)$value;

        if ($number < 0) {
            throw new InvalidArgumentException("$name cannot be negative.");
        }

        return round($number, 2);
    }

    /** Strict Y-m-d. Rejects 2026-02-31 as well as free text. */
    public static function date(mixed $value, string $name = 'Date'): string
    {
        $raw = trim((string)$value);
        $dt  = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);

        if (!$dt || $dt->format('Y-m-d') !== $raw) {
            throw new InvalidArgumentException("$name must be a valid date (YYYY-MM-DD).");
        }

        return $raw;
    }

    public static function optionalDate(mixed $value, string $name = 'Date'): ?string
    {
        $raw = trim((string)($value ?? ''));
        return $raw === '' ? null : self::date($raw, $name);
    }

    /** Enum guard. Keeps a typo out of a column MySQL would silently blank. */
    public static function inSet(mixed $value, array $allowed, string $name = 'Value'): string
    {
        $raw = strtoupper(trim((string)$value));

        if (!in_array($raw, $allowed, true)) {
            throw new InvalidArgumentException(
                "$name must be one of: " . implode(', ', $allowed) . '.'
            );
        }

        return $raw;
    }

    public static function id(mixed $value, string $name = 'Id'): int
    {
        $id = (int)$value;

        if ($id <= 0) {
            throw new InvalidArgumentException("$name is required.");
        }

        return $id;
    }

    public static function optionalId(mixed $value): ?int
    {
        $id = (int)($value ?? 0);
        return $id > 0 ? $id : null;
    }
}
