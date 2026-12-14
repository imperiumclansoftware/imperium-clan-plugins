#!/usr/bin/env node
// Extraction des chaînes traduisibles d'un domaine (le cœur ou un plugin) vers i18n/sources.json.
//
// Le texte source français est la clé de traduction (ADR 0007). Motifs reconnus :
//   TypeScript / HTML : 'texte' | t   ('a' : 'b') | t   t('texte')   i18n.t('texte')   i18nKey('texte')
//   PHP               : ->error('texte'   ->trans('texte'   Translator::mark('texte')
//                       new XxxException('texte'  (XxxException implémente TranslatableException)
//                       tableaux constants précédés d'un docblock « @i18n » (valeurs, hors clés et icônes)
//   plugin.json       : name, description, frontend.menu[].label, permissions[].label|description, roles[].name|description,
//                       settings[].label|description|choices[].label, frontend.widgets[].title|description
//
// Usage :
//   node tools/i18n/extract.mjs --domain core --out backend/i18n frontend/src frontend/projects/icc-sdk/src backend/src
//   node tools/i18n/extract.mjs --domain imperium.logs --manifest plugins/imperium-logs/plugin.json \
//        --out plugins/imperium-logs/i18n plugins/imperium-logs/backend/src frontend/projects/plugin-logs/src
//   --check : n'écrit rien, échoue si sources.json n'est pas à jour (CI).
// Les fichiers <locale>.json voisins sont élagués des sources disparues ; le nombre de manquantes est affiché.

import { readFileSync, writeFileSync, readdirSync, statSync, existsSync, mkdirSync } from 'node:fs';
import { join, extname, relative } from 'node:path';

const args = process.argv.slice(2);
const option = (name) => {
  const i = args.indexOf(name);
  if (i === -1) return undefined;
  const [value] = args.splice(i, 2).slice(1);
  return value;
};
const domain = option('--domain');
const out = option('--out');
const manifestPath = option('--manifest');
const check = args.includes('--check') && args.splice(args.indexOf('--check'), 1);
const roots = args;
if (!domain || !out || roots.length === 0) {
  console.error('Usage : extract.mjs --domain <domaine> --out <dossier> [--manifest plugin.json] [--check] <sources…>');
  process.exit(2);
}

const SKIP = new Set(['node_modules', 'dist', 'vendor', 'var', '.angular', 'coverage']);
const files = [];
const walk = (path) => {
  const stat = statSync(path);
  if (stat.isDirectory()) {
    for (const entry of readdirSync(path)) if (!SKIP.has(entry)) walk(join(path, entry));
  } else if (['.ts', '.html', '.php'].includes(extname(path)) && !path.endsWith('.spec.ts') && !path.includes('/tests/')) {
    files.push(path);
  }
};
roots.forEach(walk);

// Littéral de chaîne JS/PHP entre quotes simples, doubles ou backticks (sans interpolation).
const STR = String.raw`'((?:[^'\\\n]|\\.)*)'|"((?:[^"\\\n]|\\.)*)"|\`((?:[^\`\\$\n]|\\.)*)\``;
const unescape = (raw) => raw.replace(/\\(.)/g, '$1');
const literal = (m, offset = 1) => unescape(m[offset] ?? m[offset + 1] ?? m[offset + 2] ?? '');

const found = new Map(); // source → Set(refs)
const add = (text, ref) => {
  if (!text || !/\p{L}/u.test(text)) return;
  if (!found.has(text)) found.set(text, new Set());
  found.get(text).add(ref);
};

const translatableExceptions = new Set(['InvalidPluginException', 'MarketplaceException', 'MailerException']);
for (const file of files.filter((f) => f.endsWith('.php'))) {
  const m = readFileSync(file, 'utf8').match(/class\s+(\w+)[^{]*implements[^{]*\bTranslatableException\b/);
  if (m) translatableExceptions.add(m[1]);
}

const TS_PATTERNS = [
  new RegExp(`(?:${STR})\\s*\\|\\s*t\\b`, 'g'),
  new RegExp(`(?<![\\w$])(?:t|i18nKey)\\(\\s*(?:${STR})`, 'g'),
];
const PHP_PATTERNS = [
  new RegExp(`(?<![Ll]ogger)->(?:error|trans)\\(\\s*(?:${STR})`, 'g'),
  new RegExp(`Translator::mark\\(\\s*(?:${STR})`, 'g'),
  new RegExp(`new\\s+\\\\?(?:\\w+\\\\)*(\\w+Exception)\\(\\s*(?:${STR})`, 'g'),
];

// Commentaires retirés (exemples de documentation) ; les « // » d'une URL dans une chaîne sont conservés.
const stripComments = (code) => code.replace(/\/\*[\s\S]*?\*\//g, (c) => (/@i18n/.test(c) ? c : '')).replace(/^\s*\/\/.*$/gm, '');

for (const file of files) {
  const source = stripComments(readFileSync(file, 'utf8'));
  const ref = relative(process.cwd(), file);
  if (file.endsWith('.php')) {
    for (const [i, pattern] of PHP_PATTERNS.entries()) {
      for (const m of source.matchAll(pattern)) {
        if (i === 2 && !translatableExceptions.has(m[1])) continue;
        add(literal(m, i === 2 ? 2 : 1), ref);
      }
    }
    // Tableaux constants @i18n : valeurs chaînes (pas les clés, pas les icônes ni les droits référencés).
    for (const m of source.matchAll(/\/\*\*[^*]*@i18n[\s\S]*?\*\/\s*(?:public|private|protected)?\s*const\s+(?:array\s+)?\w+\s*=\s*\[([\s\S]*?)\n\s*\];/g)) {
      let key = null;
      for (const v of m[1].matchAll(new RegExp(`(?:${STR})(\\s*=>)?`, 'g'))) {
        if (v[4]) key = literal(v);
        else if (key !== 'icon') add(literal(v), ref);
        if (!v[4]) key = null;
      }
    }
  } else {
    for (const pattern of TS_PATTERNS) for (const m of source.matchAll(pattern)) add(literal(m), ref);
    // Ternaires traduits en bloc : (cond ? 'a' : 'b') | t
    for (const m of source.matchAll(/\(([^()]*\?[^()]*:[^()]*)\)\s*\|\s*t\b/g)) {
      for (const v of m[1].matchAll(new RegExp(STR, 'g'))) add(literal(v), ref);
    }
  }
}

if (manifestPath) {
  const manifest = JSON.parse(readFileSync(manifestPath, 'utf8'));
  const ref = relative(process.cwd(), manifestPath);
  add(manifest.name, ref);
  add(manifest.description, ref);
  for (const item of manifest.frontend?.menu ?? []) add(item.label, ref);
  for (const widget of manifest.frontend?.widgets ?? []) { add(widget.title, ref); add(widget.description, ref); }
  for (const p of manifest.permissions ?? []) { add(p.label, ref); add(p.description, ref); }
  for (const r of manifest.roles ?? []) { add(r.name, ref); add(r.description, ref); }
  for (const setting of manifest.settings ?? []) {
    add(setting.label, ref);
    add(setting.description, ref);
    for (const choice of setting.choices ?? []) add(choice.label, ref);
  }
}

const sources = [...found.keys()].sort((a, b) => a.localeCompare(b, 'fr'));
const document = JSON.stringify({ schema: 1, domain, sources }, null, 2) + '\n';
const target = join(out, 'sources.json');

if (check) {
  const current = existsSync(target) ? readFileSync(target, 'utf8') : '';
  if (current !== document) {
    console.error(`${target} n'est pas à jour : relancer l'extraction sans --check.`);
    process.exit(1);
  }
  console.log(`${target} : à jour (${sources.length} chaînes).`);
  process.exit(0);
}

mkdirSync(out, { recursive: true });
writeFileSync(target, document);
console.log(`${target} : ${sources.length} chaînes (domaine ${domain}).`);

const known = new Set(sources);
for (const file of readdirSync(out).filter((f) => /^[a-z]{2,3}(-[A-Z]{2})?\.json$/.test(f))) {
  const path = join(out, file);
  const catalog = JSON.parse(readFileSync(path, 'utf8'));
  const translations = Object.fromEntries(
    Object.entries(catalog.translations ?? {}).filter(([k]) => known.has(k)).sort(([a], [b]) => a.localeCompare(b, 'fr')),
  );
  const removed = Object.keys(catalog.translations ?? {}).length - Object.keys(translations).length;
  writeFileSync(path, JSON.stringify({ ...catalog, schema: 1, domain, translations }, null, 2) + '\n');
  const missing = sources.filter((s) => !translations[s]).length;
  console.log(`  ${file} : ${Object.keys(translations).length} traduites, ${missing} manquantes${removed ? `, ${removed} obsolètes retirées` : ''}.`);
}
