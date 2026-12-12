// The long-lived mode of the jsdom harnesses (`node tests/<name>-harness.mjs --serve`), driven by
// tests/ScriptHarnessProcess.php: node, jsdom and the libraries load once per test class instead of once per scenario.
// Each line on stdin is one scenario (JSON); each answer is one line on stdout - `HARNESS_RESULT <json>` or
// `HARNESS_ERROR <json message>` (the prefix keeps anything else a module prints to stdout apart). The harness's `run`
// gives every scenario a fresh jsdom window (and clock); scenarios run one after another, never side by side.
//
// What failed while a scenario ran - its own exception, an exception in a timer's callback, an unhandled rejection or
// an uncaught exception - fails that scenario only (one process per scenario ended there with an error).

import { createInterface } from 'node:readline';

export const RESULT = 'HARNESS_RESULT ';
export const ERROR = 'HARNESS_ERROR ';

const describe = (error) => (error instanceof Error ? (error.stack ?? String(error)) : String(error));

// `run(input)` → the scenario's result; `tolerate(input, error)` → true for an unhandled rejection the scenario expects
// (a request failing on purpose that the library rethrows)
export async function serve(run, { tolerate = () => false } = {}) {
    let current = null;
    const stray = (error) => {
        if (current !== null && !tolerate(current.input, error)) {
            current.failures.push(error);
        }
    };
    process.on('unhandledRejection', stray);
    process.on('uncaughtException', stray);

    const lines = createInterface({ input: process.stdin, crlfDelay: Infinity });
    for await (const line of lines) {
        if (line.trim() === '') {
            continue;
        }
        let answer;
        try {
            const input = JSON.parse(line);
            current = { input, failures: [] };
            const result = await run(input);
            if (current.failures.length > 0) {
                throw current.failures[0];
            }
            answer = RESULT + JSON.stringify(result);
        } catch (error) {
            answer = ERROR + JSON.stringify(describe(error));
        }
        current = null;
        await new Promise((resolve) => process.stdout.write(answer + '\n', resolve));
    }
    process.exit(0);
}
