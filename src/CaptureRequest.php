<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Byond;

use InvalidArgumentException;

/**
 * Parsed `request.txt` command emitted by Civ13/PS13 world filming probes:
 *   `<kind> <name> <scale> <seconds> [extra...]`
 */
final readonly class CaptureRequest
{
    private const string NAME_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/D';

    /**
     * @param list<string> $extras
     */
    public function __construct(
        public string $kind,
        public string $name,
        public int $scale,
        public float $seconds,
        public array $extras = [],
    ) {
        if (!in_array($this->kind, ['still', 'take'], true)) {
            throw new InvalidArgumentException("Unsupported capture request kind: '{$this->kind}'.");
        }
        if ($this->name === '.' || $this->name === '..' || str_contains($this->name, '..') || preg_match(self::NAME_PATTERN, $this->name) !== 1) {
            throw new InvalidArgumentException("Invalid capture request name: '{$this->name}'.");
        }
        if ($this->scale < 1 || $this->scale > 8) {
            throw new InvalidArgumentException("Capture scale must be between 1 and 8.");
        }
        if (!is_finite($this->seconds) || $this->seconds < 0.0) {
            throw new InvalidArgumentException('Capture duration seconds must be non-negative.');
        }
    }

    public static function parseLine(string $line): self
    {
        $trimmed = trim($line);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Empty capture request line.');
        }
        $parts = preg_split('/\s+/', $trimmed) ?: [];
        if (count($parts) < 4) {
            throw new InvalidArgumentException('Capture request requires at least: kind name scale seconds.');
        }
        $kind = strtolower($parts[0]);
        $name = $parts[1];
        if (!ctype_digit($parts[2])) {
            throw new InvalidArgumentException('Capture scale must be an integer.');
        }
        if (!is_numeric($parts[3])) {
            throw new InvalidArgumentException('Capture duration seconds must be numeric.');
        }

        return new self(
            kind: $kind,
            name: $name,
            scale: (int) $parts[2],
            seconds: (float) $parts[3],
            extras: array_slice($parts, 4),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'name' => $this->name,
            'scale' => $this->scale,
            'seconds' => $this->seconds,
            'extras' => $this->extras,
        ];
    }
}
