// Puts a minified copy of the API document beside the compiled server, so build/ runs without the repository.
import { readFileSync, writeFileSync } from 'node:fs';

const from = new URL('../../orkservice/Api/spec/openapi.v2.json', import.meta.url);
const to = new URL('../build/openapi.v2.json', import.meta.url);
writeFileSync(to, JSON.stringify(JSON.parse(readFileSync(from, 'utf8'))));
