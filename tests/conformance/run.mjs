// Runs the protocol's conformance kit against the app served by `vendor/bin/testbench serve`.
//
//   node tests/conformance/run.mjs <bundle of @panneau/protocol/conformance> [baseUrl] [--allow-skipped=<id>,…]
//
// A panel other than the default one has no uploads and no agents (decision 0033): its run
// allows the checks of those to be skipped, by id.
import { pathToFileURL } from 'node:url';
import { resolve } from 'node:path';

const args = process.argv.slice(2);
const allowed = new Set(
    args.filter((arg) => arg.startsWith('--allow-skipped=')).flatMap((arg) => arg.slice('--allow-skipped='.length).split(',')),
);
const [bundle, baseUrl = 'http://127.0.0.1:8000/panneau/api'] = args.filter((arg) => !arg.startsWith('--'));
if (bundle === undefined) {
    console.error('Usage: node tests/conformance/run.mjs <conformance bundle> [baseUrl]');
    process.exit(2);
}

const { runConformance, formatReport } = await import(pathToFileURL(resolve(bundle)).href);

const report = await runConformance({
    baseUrl,
    init: { headers: { Authorization: 'Bearer conformance' } },
    resource: 'posts',
    writes: {
        create: { title: 'Conformance', subtitle: { fr: 'Conformité', en: 'Conformance' }, status: 'draft', preview_password: 'conformance-preview' },
        update: { title: 'Conformance 2' },
    },
});

console.log(formatReport(report));

// Every check applies to the fixture app: a skipped check means something is missing, unless
// it is allowed for this panel.
const skipped = report.checks.filter((check) => check.status === 'skipped' && !allowed.has(check.id));
if (skipped.length > 0) {
    console.error(`\n${skipped.length} check(s) were skipped.`);
}
process.exit(report.passed && skipped.length === 0 ? 0 : 1);
