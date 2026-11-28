// Herkunfts-Kategorien – exakt nach docs/API.md (wie data/rules/SourceRuleEngine.kt der App):
// Regeln nach priority aufsteigend; je Regel alle Herkünfte (primäre zuerst); erster Treffer
// (Regex, Groß-/Kleinschreibung egal, Teiltreffer wie preg_match) bestimmt die Kategorie.
// Kein Treffer → „other“ mit bucketDisplayName der primären Herkunft bzw. „Sonstige“.

import { t } from './i18n.js';

export const OTHER = 'other';

const FIELDS = {
  origin: 'origin',
  ownerpackagename: 'ownerPackageName',
  relativepath: 'relativePath',
  bucketdisplayname: 'bucketDisplayName',
  takeoutdevicefolder: 'takeoutDeviceFolder',
  originalfilename: 'originalFilename',
};

export class RuleEngine {
  /** @param {{priority:number, categoryKey:string, label:string, field:string, pattern:string}[]} rules */
  constructor(rules = []) {
    this.rejected = [];
    this.compiled = rules
      .map((rule, index) => ({ rule, index }))
      .sort((a, b) => a.rule.priority - b.rule.priority || a.index - b.index)
      .map(({ rule }) => {
        const field = FIELDS[String(rule.field || '').replaceAll('_', '').toLowerCase()];
        if (!field) {
          this.rejected.push([rule, 'unknown field']);
          return null;
        }
        let regex;
        try {
          regex = new RegExp(rule.pattern, 'i');
        } catch {
          this.rejected.push([rule, 'invalid pattern']);
          return null;
        }
        return { rule, field, regex };
      })
      .filter(Boolean);
  }

  /** @returns {{key: string, label: string}} */
  categorize(sources = []) {
    const ordered = [...sources.filter((s) => s.isPrimary), ...sources.filter((s) => !s.isPrimary)];
    for (const c of this.compiled) {
      for (const s of ordered) {
        const v = s[c.field];
        if (typeof v === 'string' && c.regex.test(v)) return { key: c.rule.categoryKey, label: c.rule.label };
      }
    }
    const label = ordered[0]?.bucketDisplayName?.trim() ? ordered[0].bucketDisplayName : t('photos.rules.other');
    return { key: OTHER, label };
  }
}
