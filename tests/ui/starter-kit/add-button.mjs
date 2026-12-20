import { readFileSync, writeFileSync } from 'node:fs';

const file = process.argv[2];

function fail(message) {
    console.error(`add-button: ${message}`);
    process.exit(1);
}

if (!file) {
    fail('usage: add-button.mjs <layout file>');
}

const lines = readFileSync(file, 'utf8').split('\n');

if (lines.some((line) => line.includes('@yousefaman/feedback-board-ui'))) {
    fail(`${file} already imports the package`);
}

const lastImport = lines.findLastIndex((line) => /^import\s/.test(line));
if (lastImport === -1) {
    fail(`no import line in ${file}`);
}

const children = lines.findIndex((line) => line.includes('{children}'));
if (children === -1) {
    fail(`no {children} line in ${file}`);
}

const indent = lines[children].match(/^\s*/)[0];

lines.splice(children + 1, 0, `${indent}<ReportButton />`);
lines.splice(lastImport + 1, 0, "import { ReportButton } from '@yousefaman/feedback-board-ui/inertia';");

writeFileSync(file, lines.join('\n'));
