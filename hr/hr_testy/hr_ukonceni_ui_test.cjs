/* Regrese obnovy karty po ukončení smlouvy a ochrany rozepsaných formulářů.
 * Spouští skutečné funkce hr.js nad paměťovou náhradou DOM, bez HTTP a bez DB.
 * Spuštění: node hr/hr_testy/hr_ukonceni_ui_test.cjs
 */
'use strict';
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const source = fs.readFileSync(path.join(__dirname, '../hr_js/hr.js'), 'utf8');

/** Vyjme skutečnou funkci uzavřeného modulu; její tělo se pro test neupravuje. */
function loadFunction(name, endMarker, dependencies) {
    const start = source.indexOf(`    const ${name} =`);
    const end = source.indexOf(endMarker, start);
    assert(start >= 0 && end > start, `Chybí funkce ${name}`);
    return new Function(...Object.keys(dependencies), source.slice(start, end) + `\nreturn ${name};`)(...Object.values(dependencies));
}

/** Paměťová karta zaznamená výměny bloků; chybějící blok má stejný výsledek jako v DOM. */
function cardFixture(missing = []) {
    const changed = [];
    const keys = ['relation-picker','relation','relation-add','interruption','termination','slot','function','branches'];
    const blocks = new Map(keys.filter(key => !missing.includes(key)).map(key => [key, {
        querySelectorAll: () => [],
        replaceWith: () => changed.push(`refresh:${key}`),
        remove: () => changed.push(`remove:${key}`),
    }]));
    return {
        changed,
        querySelector: selector => blocks.get(selector.match(/^\[data-hr-employee-block="([^"]+)"\]$/)?.[1]) || null,
        querySelectorAll: () => [],
    };
}

const refresh = loadFunction('refreshEmployeeBlock', '    // Jednotlive prenosy', {
    editableForms: () => [], initHr: () => {}, initEmployeeForms: () => {},
});
const continuing = cardFixture();
refresh(continuing, cardFixture(), {dataset:{hrEmployeeForm:'termination'}});
assert(continuing.changed.includes('refresh:relation-picker'));
assert(continuing.changed.includes('refresh:relation'));
assert(continuing.changed.includes('refresh:branches'));
assert(continuing.changed.includes('refresh:slot'));
assert(continuing.changed.includes('refresh:function'));
console.log('OK: Pokračující smlouva obnoví výběr, údaje i společná přiřazení');

const last = cardFixture();
refresh(last, cardFixture(['termination','interruption']), {dataset:{hrEmployeeForm:'termination'}});
assert(last.changed.includes('remove:interruption'));
assert(last.changed.includes('remove:termination'));
assert(last.changed.includes('refresh:branches'));
console.log('OK: Poslední smlouva odstraní ukončení a přerušení bez falešné chyby obnovy');

/** Závislé změny musí zastavit skutečný submit ještě před sestavením HTTP požadavku. */
async function verifyDirtyGuard(key) {
    class Form { constructor(formKey) { this.dataset={hrEmployeeForm:formKey}; } reportValidity() { return true; } }
    const form = new Form('termination');
    const dirty = new Form(key);
    const notices = [];
    const submit = loadFunction('submitEmployeeForm', '    // Navrat na puvodni hodnotu', {
        HTMLFormElement:Form, employeeCard:() => ({contains:()=>true}), employeeForms:new Map([[form, true]]),
        employeeSaving:false, employeeChanged:() => true, editableForms:()=>[form,dirty],
        employeeNotice:(_card,_key,message) => notices.push(message),
        FormData:class { constructor() { throw new Error('Rozepsané změny nesmějí odeslat ukončení'); } },
    });
    await submit({target:form,defaultPrevented:false,preventDefault(){},stopPropagation(){}});
    assert.equal(notices.length, 1);
    assert.match(notices[0], /Nejprve uložte rozepsané změny/);
}

(async () => {
    for (const key of ['relation','relation-add','interruption','slot','function','branches']) await verifyDirtyGuard(key);
    console.log('OK: Rozepsané vztahy, přerušení i přiřazení zabrání odeslání ukončení');
})().catch(error => { console.error(error); process.exitCode = 1; });
