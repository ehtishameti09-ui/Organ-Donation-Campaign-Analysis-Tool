// The form checks must agree with the server's: both read tests/field-cases.json.
// Run: npm run test:fields   (the server side is backend/tests/Feature/FieldChecksTest.php)
import { readFileSync } from 'node:fs';
import { createServer } from 'vite';

const cases = JSON.parse(readFileSync(new URL('./field-cases.json', import.meta.url), 'utf8'));
const vite = await createServer({ server: { middlewareMode: true }, appType: 'custom', logLevel: 'error' });
const { validateName, validatePhone } = await vite.ssrLoadModule('/src/utils/auth.js');
const { validateText, cnicProblem, hospitalNumberProblem, formatPhone, formatCNIC } = await vite.ssrLoadModule('/src/utils/validation.js');

const ok = {
  name: (v) => validateName(v).ok,
  phone: (v) => validatePhone(v).ok,
  cnic: (v) => !cnicProblem(v),
  hospitalNumber: (v) => !hospitalNumberProblem(v),
  label: (v) => validateText(v, 'Field', { mode: 'label' }).ok,
  text: (v) => validateText(v, 'Field').ok,
};

let failed = 0;
let run = 0;
const expect = (what, got, want) => { run++; if (got !== want) { failed++; console.log(`FAIL ${what}: got ${JSON.stringify(got)}, want ${JSON.stringify(want)}`); } };

for (const [kind, lists] of Object.entries(cases)) {
  for (const v of lists.good) expect(`${kind} accepts ${v}`, ok[kind](v), true);
  for (const v of lists.bad) expect(`${kind} refuses ${v}`, ok[kind](v), false);
}
for (const [typed, shown] of [
  ['dfsdgsdfgdfsg', ''], ['03001234567', '0300-1234567'], ['0300-', '0300'], ['+92', '+92'], ['+9', '+9'], ['923001234567', '+92 300 1234567'],
  ['00923001234567', '+92 300 1234567'], ['+442079460958', '+442079460958'], ['0511234567', '0511-234567'],
]) {
  expect(`formatPhone ${typed}`, formatPhone(typed), shown);
  expect(`formatPhone twice ${typed}`, formatPhone(formatPhone(typed)), shown);
}
expect('formatCNIC', formatCNIC('3520212345671'), '35202-1234567-1');

await vite.close();
console.log(`${run - failed} of ${run} field checks passed`);
process.exit(failed ? 1 : 0);
