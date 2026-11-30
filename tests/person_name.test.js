const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

for (const [directory, page, fieldName] of [
    ['admin', 'millers.php', 'full_name'],
    ['admin', 'accounts.php', 'full_name'],
    ['inventory', 'suppliers.php', 'contact_person']
]) {
    test(`${page} name fields accept accented names and punctuation`, () => {
        const html = fs.readFileSync(path.join(__dirname, '..', 'public', directory, page), 'utf8');
        const fields = [...html.matchAll(new RegExp(`<input\\b[^>]*name="${fieldName}"[^>]*>`, 'g'))];
        assert.equal(fields.length, 2);
        for (const [field] of fields) {
            const pattern = field.match(/\bpattern="([^"]+)"/)[1];
            const validator = new RegExp(`^(?:${pattern})$`, 'v');
            for (const name of ['Jean-Luc', "O'Neill", 'O\u2019Neill', '\u00c9lodie', 'Jose\u0301']) {
                assert.equal(validator.test(name), true, `${name} should be accepted`);
            }
            for (const name of ['  ', "'-", 'Jane2', 'Jane@Doe']) {
                assert.equal(validator.test(name), false, `${name} should be rejected`);
            }
        }
    });
}
