<?php

declare(strict_types=1);

namespace Polder\Http;

use Polder\I18n\Translator;
use Polder\Crypto\Uuid;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Hilfen zum Lesen und Prüfen von Anfragen. Fehler werden gesammelt und als
 * 422 validation_failed mit "fields" gemeldet.
 */
final class Input
{
    public const MAX_JSON_BYTES = 2_097_152;

    /** @var array<string, string> */
    private array $errors = [];

    /** @param array<string, mixed> $data */
    public function __construct(private readonly array $data)
    {
    }

    /** JSON-Body als Objekt lesen (400 bei ungültigem JSON, 413 bei zu großem Body). */
    public static function json(ServerRequestInterface $request): self
    {
        $body = $request->getBody();
        $raw = '';
        while (!$body->eof()) {
            $raw .= $body->read(65536);
            if (strlen($raw) > self::MAX_JSON_BYTES) {
                throw ApiException::payloadTooLarge();
            }
        }
        if (trim($raw) === '') {
            return new self([]);
        }
        try {
            $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ApiException::badRequest('err.invalid_json');
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw ApiException::badRequest('err.json_object_expected');
        }
        return new self($data);
    }

    /** @param array<string, mixed> $data */
    public static function of(array $data): self
    {
        return new self($data);
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    public function raw(string $key): mixed
    {
        return $this->data[$key] ?? null;
    }

    /** Unterobjekt; fehlt es, wird ein leeres Objekt geliefert. */
    public function object(string $key, bool $required = false): self
    {
        $v = $this->data[$key] ?? null;
        if ($v === null) {
            if ($required) {
                $this->errors[$key] = 'err.required';
            }
            return new self([]);
        }
        if (!is_array($v) || ($v !== [] && array_is_list($v))) {
            $this->errors[$key] = 'err.object_expected';
            return new self([]);
        }
        return new self($v);
    }

    public function string(string $key, bool $required = false, int $maxLength = 1000, ?string $pattern = null): ?string
    {
        $v = $this->data[$key] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                $this->errors[$key] = 'err.required';
            }
            return null;
        }
        if (!is_string($v)) {
            $this->errors[$key] = 'err.text_expected';
            return null;
        }
        if (mb_strlen($v) > $maxLength || str_contains($v, "\0") || !mb_check_encoding($v, 'UTF-8')) {
            $this->errors[$key] = Translator::m('err.max_length_utf8', ['max' => $maxLength]);
            return null;
        }
        if ($pattern !== null && !preg_match($pattern, $v)) {
            $this->errors[$key] = 'err.invalid_format';
            return null;
        }
        return $v;
    }

    public function int(string $key, bool $required = false, int $min = PHP_INT_MIN, int $max = PHP_INT_MAX): ?int
    {
        $v = $this->data[$key] ?? null;
        if ($v === null) {
            if ($required) {
                $this->errors[$key] = 'err.required';
            }
            return null;
        }
        if (is_float($v) && floor($v) === $v && abs($v) < 9.0e15) {
            $v = (int) $v;
        }
        if (!is_int($v)) {
            $this->errors[$key] = 'err.integer_expected';
            return null;
        }
        if ($v < $min || $v > $max) {
            $this->errors[$key] = Translator::m('err.value_outside_range', ['min' => $min, 'max' => $max]);
            return null;
        }
        return $v;
    }

    public function float(string $key, float $min = -INF, float $max = INF): ?float
    {
        $v = $this->data[$key] ?? null;
        if ($v === null) {
            return null;
        }
        if (!is_int($v) && !is_float($v)) {
            $this->errors[$key] = 'err.number_expected';
            return null;
        }
        $f = (float) $v;
        if (!is_finite($f) || $f < $min || $f > $max) {
            $this->errors[$key] = 'err.value_out_of_range';
            return null;
        }
        return $f;
    }

    public function bool(string $key, bool $required = false): ?bool
    {
        $v = $this->data[$key] ?? null;
        if ($v === null) {
            if ($required) {
                $this->errors[$key] = 'err.required';
            }
            return null;
        }
        if (!is_bool($v)) {
            $this->errors[$key] = 'err.true_false_expected';
            return null;
        }
        return $v;
    }

    /** @param list<string> $allowed */
    public function enum(string $key, array $allowed, bool $required = false): ?string
    {
        $v = $this->string($key, $required, 100);
        if ($v !== null && !in_array($v, $allowed, true)) {
            $this->errors[$key] = Translator::m('err.allowed', ['values' => implode(', ', $allowed)]);
            return null;
        }
        return $v;
    }

    public function timestamp(string $key, bool $required = false): ?\DateTimeImmutable
    {
        $v = $this->data[$key] ?? null;
        if ($v === null) {
            if ($required) {
                $this->errors[$key] = 'err.required';
            }
            return null;
        }
        $t = Time::parse($v);
        if ($t === null) {
            $this->errors[$key] = 'err.timestamp_in_iso_8601_format_expected';
        }
        return $t;
    }

    /**
     * Liste von Texten, die einem Muster entsprechen müssen.
     *
     * @return list<string>
     */
    public function stringList(string $key, string $pattern, int $maxItems, bool $required = true): array
    {
        $v = $this->data[$key] ?? null;
        if ($v === null) {
            if ($required) {
                $this->errors[$key] = 'err.required';
            }
            return [];
        }
        if (!is_array($v) || !array_is_list($v)) {
            $this->errors[$key] = 'err.list_expected';
            return [];
        }
        if (count($v) > $maxItems) {
            $this->errors[$key] = Translator::m('err.max_entries', ['max' => $maxItems]);
            return [];
        }
        $out = [];
        foreach ($v as $i => $item) {
            if (!is_string($item) || !preg_match($pattern, $item)) {
                $this->errors[$key] = Translator::m('err.entry_invalid', ['index' => $i]);
                return [];
            }
            $out[] = $item;
        }
        return $out;
    }

    /** @return list<string> */
    public function uuidList(string $key, int $maxItems): array
    {
        return array_values(array_unique(array_map(
            'strtolower',
            $this->stringList($key, '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $maxItems),
        )));
    }

    /** Fehler eines Felds entfernen und liefern (nachsichtige Prüfung optionaler Felder). */
    public function takeError(string $key): ?string
    {
        $e = $this->errors[$key] ?? null;
        unset($this->errors[$key]);
        return $e;
    }

    public function addError(string $key, string $message): void
    {
        $this->errors[$key] = $message;
    }

    /** Fehler eines Unterobjekts unter Präfix übernehmen (z. B. "source.originalFilename"). */
    public function merge(string $prefix, self $child): void
    {
        foreach ($child->errors as $k => $m) {
            $this->errors[$prefix . '.' . $k] = $m;
        }
        $child->errors = [];
    }

    /** @return array<string, string> */
    public function errors(): array
    {
        return $this->errors;
    }

    /** Wirft 422 validation_failed, falls Fehler gesammelt wurden. */
    public function validate(): void
    {
        if ($this->errors !== []) {
            throw ApiException::validation($this->errors);
        }
    }

    /** Query-Parameter als Ganzzahl in Grenzen (sonst Standard). */
    public static function queryInt(ServerRequestInterface $request, string $key, int $default, int $min, int $max): int
    {
        $v = $request->getQueryParams()[$key] ?? null;
        if ($v === null || $v === '') {
            return $default;
        }
        if (!is_string($v) || !preg_match('/^-?\d{1,18}$/', $v)) {
            throw ApiException::badRequest(Translator::m('err.invalid_parameter', ['name' => $key]));
        }
        return max($min, min($max, (int) $v));
    }

    public static function queryString(ServerRequestInterface $request, string $key): ?string
    {
        $v = $request->getQueryParams()[$key] ?? null;
        if ($v === null || $v === '') {
            return null;
        }
        if (!is_string($v) || strlen($v) > 512) {
            throw ApiException::badRequest(Translator::m('err.invalid_parameter', ['name' => $key]));
        }
        return $v;
    }

    /** UUID aus einem Pfad-Argument; ungültig → 404 (wie „gibt es nicht“). */
    public static function uuidArg(mixed $value): string
    {
        if (!is_string($value) || !Uuid::isValid($value)) {
            throw ApiException::notFound();
        }
        return strtolower($value);
    }
}
