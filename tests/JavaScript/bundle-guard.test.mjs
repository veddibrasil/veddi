import test from 'node:test';
import assert from 'node:assert/strict';
import { BUNDLE_KEY, claimBundle } from '../../resources/js/admin/bundle-guard.js';

test('primeiro bundle da aba fica registrado', () => {
    const win = {};

    assert.equal(claimBundle(win, '/build/assets/app-AAA.js'), true);
    assert.equal(win[BUNDLE_KEY], '/build/assets/app-AAA.js');
});

test('mesmo bundle de novo (módulo reavaliado) segue normal', () => {
    const win = {};
    claimBundle(win, '/build/assets/app-AAA.js');

    assert.equal(claimBundle(win, '/build/assets/app-AAA.js'), true);
});

test('bundle de deploy novo injetado por wire:navigate pede recarga e não troca o registro', () => {
    const win = {};
    claimBundle(win, '/build/assets/app-AAA.js');

    assert.equal(claimBundle(win, '/build/assets/app-BBB.js'), false);
    assert.equal(win[BUNDLE_KEY], '/build/assets/app-AAA.js');
});
