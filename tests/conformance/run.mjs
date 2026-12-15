// Runs the protocol's conformance kit against the app served by `vendor/bin/testbench serve`.
//
//   node tests/conformance/run.mjs <bundle of @panneau/protocol/conformance> [baseUrl] [--allow-skipped=<id>,…] [--expect-name=<name>]
//
// A panel other than the default one has no uploads and no agents (decision 0033): its run
// allows the checks of those to be skipped, by id. `--expect-name` checks that the definition is
// the one of that panel, not the default panel's answering in its place.
import { pathToFileURL } from 'node:url';
import { resolve } from 'node:path';

const args = process.argv.slice(2);
const allowed = new Set(
    args.filter((arg) => arg.startsWith('--allow-skipped=')).flatMap((arg) => arg.slice('--allow-skipped='.length).split(',')),
);
const expectedName = args.find((arg) => arg.startsWith('--expect-name='))?.slice('--expect-name='.length);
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
        // A comment goes with a post: the delete of posts offers it (panneau-js decision 0137)
        related: { resource: 'comments', values: (id) => ({ body: 'About it', post_id: Number(id) }) },
    },
});

console.log(formatReport(report));

let wrongPanel = false;
if (expectedName !== undefined) {
    const definition = await (await fetch(`${baseUrl}/definition`, { headers: { Authorization: 'Bearer conformance', Accept: 'application/json' } })).json();
    const path = new URL(baseUrl).pathname;
    if (definition.name !== expectedName || definition.api?.baseUrl !== path) {
        console.error(`\nThe definition is not the panel's: name "${definition.name}", API "${definition.api?.baseUrl}", expected "${expectedName}" and "${path}".`);
        wrongPanel = true;
    }
}

// Every check applies to the fixture app: a skipped check means something is missing, unless
// it is allowed for this panel.
const skipped = report.checks.filter((check) => check.status === 'skipped' && !allowed.has(check.id));
if (skipped.length > 0) {
    console.error(`\n${skipped.length} check(s) were skipped.`);
}
process.exit(report.passed && skipped.length === 0 && !wrongPanel ? 0 : 1);
