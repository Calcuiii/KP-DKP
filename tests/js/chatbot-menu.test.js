import assert from 'node:assert/strict';
import { test } from 'node:test';
import { resolveMenuCommand } from '../../resources/js/chatbot-menu.js';

test('0 is always navigation, never a question sent to the API', () => {
    for (const topic of [null, 'magang', 'wopps']) {
        assert.deepEqual(resolveMenuCommand(' 0 ', topic), { type: 'service', topic: null });
    }
});

test('numbers follow the active menu instead of leaking into lexical retrieval', () => {
    assert.deepEqual(resolveMenuCommand('1', null), { type: 'service', topic: 'magang' });
    assert.deepEqual(resolveMenuCommand('2', null), { type: 'service', topic: 'wopps' });
    assert.deepEqual(resolveMenuCommand('1', 'magang'), {
        type: 'question', question: 'Bagaimana alur pengajuan Magang / PKL?',
    });
    assert.deepEqual(resolveMenuCommand('1', 'wopps'), {
        type: 'question', question: 'Apa saja persyaratan pengajuan penelitian atau permintaan data?',
    });
    assert.deepEqual(resolveMenuCommand('4', 'magang'), {
        type: 'question', question: 'Bagaimana laporan dan penyelesaian kegiatan Magang / PKL?',
    });
    assert.equal(resolveMenuCommand('5', 'wopps').type, 'invalid');
    assert.equal(resolveMenuCommand('9', null).type, 'invalid');
    assert.equal(resolveMenuCommand('00', 'magang').type, 'invalid');
});

test('free questions, including questions with numbers, stay intact', () => {
    const question = 'Bolehkah magang selama 3 bulan?';
    for (const topic of [null, 'magang', 'wopps']) {
        assert.deepEqual(resolveMenuCommand(` ${question} `, topic), { type: 'question', question });
    }
});
