import { Injectable, signal } from '@angular/core';
import { Lang } from '../models';

type TranslationValue = string | { [key: string]: TranslationValue };
type Dictionary = { [key: string]: TranslationValue };

const STORAGE_KEY = 'chessrank.lang';
const SUPPORTED: Lang[] = ['en', 'tr', 'es'];

const LOCALES: Record<Lang, string> = {
  en: 'en-GB',
  tr: 'tr-TR',
  es: 'es-ES',
};

@Injectable({ providedIn: 'root' })
export class TranslateService {
  readonly lang = signal<Lang>('en');
  readonly languages: ReadonlyArray<{ code: Lang; labelKey: string }> = [
    { code: 'en', labelKey: 'languages.en' },
    { code: 'tr', labelKey: 'languages.tr' },
    { code: 'es', labelKey: 'languages.es' },
  ];

  private readonly dictionaries = new Map<Lang, Dictionary>();
  private initializing: Promise<void> | null = null;

  init(): Promise<void> {
    if (this.initializing !== null) {
      return this.initializing;
    }

    this.initializing = this.initialize();
    return this.initializing;
  }

  private async initialize(): Promise<void> {
    const stored = localStorage.getItem(STORAGE_KEY);
    const candidate =
      stored !== null && SUPPORTED.includes(stored as Lang) ? (stored as Lang) : 'en';

    try {
      const [selected, english] = await Promise.all([
        this.loadDictionary(candidate),
        candidate === 'en' ? Promise.resolve<Dictionary | null>(null) : this.loadDictionary('en'),
      ]);
      if (english !== null) {
        this.dictionaries.set('en', english);
      }
      this.dictionaries.set(candidate, selected);
      this.lang.set(candidate);
      document.documentElement.lang = candidate;
    } catch (error) {
      console.error('Failed to load translations', error);
      this.dictionaries.set('en', {});
      this.lang.set('en');
      document.documentElement.lang = 'en';
    }
  }

  async setLanguage(lang: Lang): Promise<void> {
    if (!SUPPORTED.includes(lang)) {
      return;
    }

    try {
      if (!this.dictionaries.has(lang)) {
        const dictionary = await this.loadDictionary(lang);
        this.dictionaries.set(lang, dictionary);
      }
      this.lang.set(lang);
      localStorage.setItem(STORAGE_KEY, lang);
      document.documentElement.lang = lang;
    } catch (error) {
      console.error(`Failed to load language ${lang}`, error);
    }
  }

  instant(key: string, params?: Record<string, string | number>): string {
    const primary = this.lookup(this.dictionaries.get(this.lang()), key);
    const fallback = this.lang() === 'en' ? null : this.lookup(this.dictionaries.get('en'), key);
    const template = primary ?? fallback ?? key;

    if (params === undefined) {
      return template;
    }

    return template.replace(/\{(\w+)\}/g, (match, token: string) => {
      const value = params[token];
      return value === undefined ? match : String(value);
    });
  }

  has(key: string): boolean {
    return this.lookup(this.dictionaries.get(this.lang()), key) !== null;
  }

  errorText(code: string): string {
    const key = `errors.${code}`;
    return this.has(key) ? this.instant(key) : this.instant('errors.UNKNOWN_ERROR');
  }

  formatDate(value: string): string {
    if (value === '') {
      return '';
    }
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
      return value;
    }
    return new Intl.DateTimeFormat(LOCALES[this.lang()], {
      dateStyle: 'medium',
      timeStyle: 'short',
    }).format(date);
  }

  formatNumber(value: number): string {
    return new Intl.NumberFormat(LOCALES[this.lang()]).format(value);
  }

  colorLabel(color: 'white' | 'black' | 'random'): string {
    return this.instant(`common.${color}`);
  }

  timeControlLabel(time: string): string {
    return this.instant(`time.${time}`);
  }

  incrementLabel(increment: number): string {
    return this.instant(`time.inc${increment}`);
  }

  rankLabel(nameKey: string): string {
    return this.instant(nameKey);
  }

  private async loadDictionary(lang: Lang): Promise<Dictionary> {
    const url = new URL(`assets/i18n/${lang}.json`, document.baseURI).toString();
    const response = await fetch(url, { cache: 'no-cache' });
    if (!response.ok) {
      throw new Error(`Translation request failed with status ${response.status}`);
    }
    return (await response.json()) as Dictionary;
  }

  private lookup(dictionary: Dictionary | undefined, key: string): string | null {
    if (dictionary === undefined) {
      return null;
    }

    let node: TranslationValue | undefined = dictionary;
    for (const part of key.split('.')) {
      if (typeof node !== 'object' || node === null) {
        return null;
      }
      node = node[part];
      if (node === undefined) {
        return null;
      }
    }

    return typeof node === 'string' ? node : null;
  }
}
