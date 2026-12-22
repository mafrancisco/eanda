<?php

namespace App\Reports;

/** One column of a report: how to read it, show it and total it. */
final readonly class Column
{
    public const TEXT = 'text';

    public const MONEY = 'money';

    public const INT = 'int';

    public const DECIMAL = 'decimal';

    public const DATE = 'date';

    public const DATETIME = 'datetime';

    /**
     * @param  literal-string  $key
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $type = self::TEXT,
        /** Add this column up in the totals row. */
        public bool $total = false,
    ) {}

    /** @param  literal-string  $key */
    public static function text(string $key, string $label): self
    {
        return new self($key, $label);
    }

    /** @param  literal-string  $key */
    public static function money(string $key, string $label, bool $total = true): self
    {
        return new self($key, $label, self::MONEY, $total);
    }

    /** @param  literal-string  $key */
    public static function int(string $key, string $label, bool $total = true): self
    {
        return new self($key, $label, self::INT, $total);
    }

    /** @param  literal-string  $key */
    public static function decimal(string $key, string $label): self
    {
        return new self($key, $label, self::DECIMAL);
    }

    /** @param  literal-string  $key */
    public static function date(string $key, string $label): self
    {
        return new self($key, $label, self::DATE);
    }

    /** @param  literal-string  $key */
    public static function datetime(string $key, string $label): self
    {
        return new self($key, $label, self::DATETIME);
    }

    public function isNumeric(): bool
    {
        return in_array($this->type, [self::MONEY, self::INT, self::DECIMAL], true);
    }

    /** @return array{key: string, label: string, type: string, total: bool} */
    public function toArray(): array
    {
        return ['key' => $this->key, 'label' => $this->label, 'type' => $this->type, 'total' => $this->total];
    }
}
