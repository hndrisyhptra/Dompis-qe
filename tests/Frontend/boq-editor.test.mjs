import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
const component = source.slice(source.indexOf('window.boqEditor ='), source.indexOf('window.importUploadForm ='));
const encode = value => Buffer.from(JSON.stringify(value)).toString('base64');
const options = [
    { id: 1, code: 'M-KEEP', name: 'Kabel feeder', unit: 'meter', type: 'MATERIAL' },
    { id: 2, code: 'M-REMOVE', name: 'ODP tambahan', unit: 'unit', type: 'MATERIAL' },
    { id: 3, code: 'J-KEEP', name: 'Jasa pasang', unit: 'meter', type: 'JASA' },
];
function editor(settings = {}, available = options) {
    const window = {};
    vm.runInNewContext(component, { window, atob, btoa, document: { querySelector: () => null } });
    return window.boqEditor(encode([
        { designator_id: 1, qty: 10, qty_actual: 7, existing: true, can_delete: false },
        { designator_id: 2, qty: 3, qty_actual: null, existing: true, can_delete: true },
    ]), encode(available), settings);
}

test('baris BOQ berbagi objek katalog dan pencarian tetap membatasi hasil dengan item terpilih di depan', () => {
    const window = {};
    let decodes = 0;
    vm.runInNewContext(component, { window, atob: value => { decodes++; return atob(value); }, btoa, document: { querySelector: () => null } });
    const available = Array.from({ length: 200 }, (_, i) => ({ id: i + 1, code: `M-${i}`, name: `Material ${i}`, type: 'MATERIAL' }));
    const encoded = encode(available);
    const first = window.boqEditor(encode([]), encoded, { materialOnly: true });
    const second = window.boqEditor(encode([]), encoded, { materialOnly: true });
    assert.equal(decodes, 3); // Two small item lists, one master catalog.
    assert.equal(first.options[0], second.options[0]);
    assert.equal(first.filteredOptions('material', 200).length, 60);
    assert.equal(first.filteredOptions('material', 200)[0].id, 200);
    assert.equal(first.selectedOptionLabel(200), 'M-199 · Material 199');
    const changed = window.boqEditor(encode([]), encode([{ id: 201, code: 'M-NEW', name: 'New', type: 'MATERIAL' }]), {});
    assert.equal(changed.options.length, 1);
    assert.equal(changed.options[0].id, 201);
});

test('jasa ditutup untuk OPEX meski designator jasa termasuk pengecualian aktual', () => {
    const actual = editor({ materialOnly: true }, [...options, { id: 4, code: 'J-Coring', name: 'Coring', type: 'JASA', fixed_actual: true }]);
    assert.deepEqual(Array.from(actual.options, value => value.code), ['M-KEEP', 'M-REMOVE']);
    assert.equal(actual.filteredOptions('Coring', '').length, 0);
});

test('CAPEX menyediakan semua jasa dan editor OPEX tetap material saja', () => {
    const actual = editor({ materialOnly: true, allServices: true, maxItems: 100 });
    assert.deepEqual(Array.from(actual.options, value => value.code), ['M-KEEP', 'M-REMOVE', 'J-KEEP']);
    assert.deepEqual(Array.from(actual.filteredOptions('feeder', ''), value => value.code), ['M-KEEP']);
    assert.equal(actual.filteredOptions('Jasa', '').length, 1);
    const plan = editor({ materialOnly: true }, [...options, { id: 4, code: 'J-Coring', name: 'Coring', type: 'JASA', fixed_actual: true }]);
    assert.deepEqual(Array.from(plan.options, value => value.code), ['M-KEEP', 'M-REMOVE']);
    assert.equal(editor().options.length, 3);
});

test('hapus memerlukan konfirmasi dan tidak menghapus item yang sudah aktual/evidence', () => {
    const actual = editor({ materialOnly: true });
    actual.requestDrop(0);
    assert.equal(actual.dropConfirm, false);
    actual.requestDrop(1);
    assert.equal(actual.dropConfirm, true);
    assert.equal(actual.items.length, 2);
    actual.confirmDrop();
    assert.equal(actual.items.length, 1);
    assert.equal(actual.items[0].qty_actual, 7);
    // Memalsukan indeks di client tetap tidak boleh melewati proteksi UI.
    actual.add();
    actual.pendingDropIndex = 0;
    actual.confirmDrop();
    assert.equal(actual.items.length, 2);
});

test('tambah, pilih, cegah duplikasi, dan batas item tetap bekerja', () => {
    const actual = editor({ materialOnly: true, maxItems: 3 });
    actual.add();
    assert.equal(actual.items.length, 3);
    assert.equal(actual.items[2].open, true);
    assert.equal(actual.items[2].qty, 1);
    assert.equal(actual.optionUsedByOther(1, 2), true);
    actual.add();
    assert.equal(actual.items.length, 3);
    actual.selectOption(actual.items[2], { id: 10 });
    assert.equal(actual.items[2].designator_id, '10');
    assert.equal(actual.items[2].open, false);
});

test('batal/open ulang mengembalikan data asli dan membatalkan semua konfirmasi', () => {
    const actual = editor({ materialOnly: true });
    actual.openEdit();
    actual.items[0].qty = 25;
    actual.saveConfirm = true;
    actual.requestDrop(1);
    actual.closeEdit();
    assert.equal(actual.edit, false);
    assert.equal(actual.saveConfirm, false);
    assert.equal(actual.dropConfirm, false);
    actual.openEdit();
    assert.equal(actual.items[0].qty, 10);
    assert.equal(actual.items[0].can_delete, false);
    assert.equal(actual.items[0].qty_actual, 7);
});
