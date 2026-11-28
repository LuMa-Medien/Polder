<?php

declare(strict_types=1);

namespace Polder\Workspace;

use Polder\I18n\Translator;
use Polder\Db\Database;
use Polder\Http\Input;

/**
 * Urhebernennung und Nutzungsrechte je Workspace-Link (docs/API.md „Urhebernennung und Nutzungsrechte bei
 * Link-Uploads“): Einstellungen der Verwaltung prüfen, öffentliche Angaben liefern und beim Anlegen eines
 * Link-Uploads die Angaben des Hochladenden prüfen.
 *
 * Der Nutzungsrechtstext wird nur gespeichert, nicht inhaltlich vorgegeben (den Vorgabetext füllen Web/App vor).
 * Text-ID = SHA-256 (hex) über den gespeicherten UTF-8-Text (Zeilenenden als LF, Leerraum am Rand entfernt).
 * Bestätigte Texte stehen je Konto und Text-ID genau einmal in workspace_consent_texts – schon beim Anlegen des
 * Uploads, damit eine spätere Textänderung den Nachweis nicht verfälscht.
 */
final class WorkspaceConsent
{
    public const TEXT_MIN = 20;
    public const TEXT_MAX = 4000;
    public const INSTAGRAM = '/^[A-Za-z0-9._]{1,30}$/';
    public const TIKTOK = '/^[A-Za-z0-9._]{2,24}$/';
    /** Freitext für eine weitere Plattform (ohne Profil-Link). */
    public const OTHER_MAX = 50;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Felder attributionEnabled/usageRights aus POST /workspaces/{id}/links bzw. PATCH /workspace-links/{id}.
     * Fehler landen in $in; null-Werte = nicht angegeben (bleibt beim Bearbeiten unverändert).
     *
     * @param array<string, mixed>|null $link bisherige Zeile beim Bearbeiten
     * @return array{attribution: ?bool, enabled: ?bool, textGiven: bool, text: ?string}
     */
    public function linkInput(Input $in, ?array $link): array
    {
        $attribution = $in->bool('attributionEnabled');
        $out = ['attribution' => $attribution, 'enabled' => null, 'textGiven' => false, 'text' => null];
        if (!$in->has('usageRights')) {
            return $out;
        }
        $rights = $in->object('usageRights');
        $out['enabled'] = $rights->bool('enabled');
        if ($rights->has('text')) {
            $out['textGiven'] = true;
            $raw = $rights->raw('text');
            if ($raw !== null) {
                $out['text'] = self::textInput($rights, $raw);
            }
        }
        $in->merge('usageRights', $rights);
        $enabled = $out['enabled'] ?? (bool) ($link['usage_rights_enabled'] ?? false);
        $text = $out['textGiven'] ? $out['text'] : ($link['usage_rights_text'] ?? null);
        if ($enabled && $text === null && !array_key_exists('usageRights.text', $in->errors())) {
            $in->addError('usageRights.text', Translator::m('err.required_when_usage_rights_requested', ['min' => self::TEXT_MIN, 'max' => self::TEXT_MAX]));
        }
        return $out;
    }

    /** Klartext 20…4000 Zeichen, Zeilenumbrüche und Tabulatoren erlaubt, keine anderen Steuerzeichen, kein HTML. */
    private static function textInput(Input $rights, mixed $raw): ?string
    {
        if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8')) {
            $rights->addError('text', 'err.text_expected');
            return null;
        }
        $text = self::normalizeText($raw);
        $len = mb_strlen($text);
        if ($len < self::TEXT_MIN || $len > self::TEXT_MAX) {
            $rights->addError('text', Translator::m('err.length_range', ['min' => self::TEXT_MIN, 'max' => self::TEXT_MAX]));
            return null;
        }
        if (preg_match('/[^\P{Cc}\n\t]/u', $text)) {
            $rights->addError('text', 'err.no_control_characters_except_line_breaks');
            return null;
        }
        if (preg_match('#<\s*/?\s*[A-Za-z!?]#', $text)) {
            $rights->addError('text', 'err.plain_text_only_no_html');
            return null;
        }
        return $text;
    }

    public static function normalizeText(string $text): string
    {
        $nfc = \Normalizer::normalize(str_replace(["\r\n", "\r"], "\n", $text), \Normalizer::FORM_C);
        return trim(is_string($nfc) ? $nfc : $text);
    }

    /** Text-ID (hex) zu einem gespeicherten Text. */
    public static function textId(string $text): string
    {
        return hash('sha256', $text);
    }

    /**
     * Zusatzfelder für GET /public/workspace (nach Entsperren). Ohne Hochladen-Recht: alles aus.
     *
     * @return array{attributionEnabled: bool, usageRights: array{enabled: bool, text: ?string, textId: ?string}}
     */
    public function publicInfo(WorkspaceContext $ctx): array
    {
        $s = $this->settings($ctx);
        $text = $s['usageEnabled'] ? $s['text'] : null;
        return [
            'attributionEnabled' => $s['attribution'],
            'usageRights' => ['enabled' => $text !== null, 'text' => $text, 'textId' => $text === null ? null : self::textId($text)],
        ];
    }

    /**
     * Angaben beim Anlegen eines Link-Uploads prüfen (Fehler in $in). attribution nur bei attributionEnabled
     * (sonst ignoriert), usageRightsAccepted muss bei eingeschaltetem Nutzungsrecht die aktuelle Text-ID sein.
     * Führendes „@“ und Leerraum am Rand der Benutzernamen werden entfernt.
     *
     * @return array{attribution: array{creditRequired: bool, instagram: ?string, tiktok: ?string, other: ?string}|null, textId: ?string, text: ?string}
     */
    public function uploadInput(WorkspaceContext $ctx, Input $in, ?string $uploaderName): array
    {
        $s = $this->settings($ctx);
        $attribution = null;
        if ($s['attribution'] && $in->raw('attribution') !== null) {
            $a = $in->object('attribution');
            $credit = $a->bool('creditRequired') ?? false;
            $names = [];
            foreach (['instagram' => self::INSTAGRAM, 'tiktok' => self::TIKTOK, 'other' => null] as $key => $pattern) {
                $names[$key] = self::username($a, $key, $pattern);
            }
            if ($credit && $uploaderName === null && array_filter($names, fn (?string $v): bool => $v !== null) === []
                && !array_intersect_key($a->errors(), $names)) {
                $a->addError('creditRequired', 'err.credit_needs_a_name');
            }
            $in->merge('attribution', $a);
            if ($credit || array_filter($names, fn (?string $v): bool => $v !== null) !== []) {
                $attribution = ['creditRequired' => $credit] + $names;
            }
        }
        $textId = null;
        $text = null;
        if ($s['usageEnabled'] && $s['text'] !== null) {
            $current = self::textId($s['text']);
            $given = $in->raw('usageRightsAccepted');
            if (!is_string($given) || $given === '') {
                $in->addError('usageRightsAccepted', 'err.please_confirm_the_usage_rights');
            } elseif (!hash_equals($current, strtolower($given))) {
                $in->addError('usageRightsAccepted', 'err.usage_rights_text_changed');
            } else {
                $textId = $current;
                $text = $s['text'];
            }
        }
        return ['attribution' => $attribution, 'textId' => $textId, 'text' => $text];
    }

    /** Bestätigten Text einmal je Konto und Text-ID ablegen. */
    public function storeText(int $ownerId, string $textId, string $text): void
    {
        $this->db->exec(
            "INSERT INTO workspace_consent_texts (owner_id, text_id, text) VALUES (?, decode(?, 'hex'), ?) ON CONFLICT DO NOTHING",
            [$ownerId, $textId, $text],
        );
    }

    private static function username(Input $a, string $key, ?string $pattern): ?string
    {
        $v = $a->raw($key);
        if ($v === null) {
            return null;
        }
        if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) {
            $a->addError($key, 'err.text_expected');
            return null;
        }
        $v = trim($v);
        if (str_starts_with($v, '@')) {
            $v = ltrim(substr($v, 1));
        }
        if ($v === '') {
            return null;
        }
        if ($pattern !== null && !preg_match($pattern, $v)) {
            $a->addError($key, $key === 'instagram'
                ? '1…30 Zeichen: Buchstaben, Ziffern, Punkt, Unterstrich'
                : '2…24 Zeichen: Buchstaben, Ziffern, Punkt, Unterstrich');
            return null;
        }
        if ($pattern === null && (mb_strlen($v) > self::OTHER_MAX || preg_match('/\p{Cc}/u', $v))) {
            $a->addError($key, Translator::m('err.chars_no_control_range', ['max' => self::OTHER_MAX]));
            return null;
        }
        return $v;
    }

    /** @return array{attribution: bool, usageEnabled: bool, text: ?string} */
    private function settings(WorkspaceContext $ctx): array
    {
        if (!$ctx->canUpload) {
            return ['attribution' => false, 'usageEnabled' => false, 'text' => null];
        }
        $r = $this->db->one(
            'SELECT attribution_enabled, usage_rights_enabled, usage_rights_text FROM workspace_links WHERE id = ?',
            [$ctx->linkId],
        ) ?? [];
        return [
            'attribution' => ($r['attribution_enabled'] ?? false) === true,
            'usageEnabled' => ($r['usage_rights_enabled'] ?? false) === true,
            'text' => is_string($r['usage_rights_text'] ?? null) ? $r['usage_rights_text'] : null,
        ];
    }
}
