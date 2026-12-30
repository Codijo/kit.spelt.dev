/**
 * Dias que faltam para o teste acabar, e o que o banner diz em cada um. Roda no container:
 *
 *   node --test tests/Browser/trial_days.test.mjs
 *
 * Os instantes estão em UTC, como a API manda; São Paulo é três horas a menos.
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import me from '../../resources/js/stores/me.js';

/** O store de uma conta em teste até `endsAt`, com o relógio parado em `now`. */
function trialAt(t, now, endsAt) {
    t.mock.timers.enable({ apis: ['Date'], now: new Date(now) });

    return Object.assign(me(), {
        loaded: true,
        hasAccess: true,
        subscription: { status: 'active', trial_ends_at: endsAt },
    });
}

test('na véspera, termina amanhã, mesmo com menos ou mais de 24 horas pela frente', (t) => {
    // Teste até 08/12 às 14h; agora são 9h e depois 23h do dia 07.
    const store = trialAt(t, '2026-12-07T12:00:00Z', '2026-12-08T17:00:00Z');
    assert.equal(store.trialDaysLeft(), 1);
    assert.match(store.nudge().text, /termina amanhã/);

    t.mock.timers.setTime(Date.parse('2026-12-08T02:00:00Z'));
    assert.equal(store.trialDaysLeft(), 1);
    assert.match(store.nudge().text, /termina amanhã/);
});

test('na manhã do último dia, termina hoje', (t) => {
    const store = trialAt(t, '2026-12-08T11:00:00Z', '2026-12-08T17:00:00Z');
    assert.equal(store.trialDaysLeft(), 0);
    assert.match(store.nudge().text, /termina hoje/);
});

test('teste que acaba às 22h de São Paulo termina nesse dia, embora em UTC já seja o seguinte', (t) => {
    // 08/12 às 22h em São Paulo é 09/12 à 1h em UTC.
    const store = trialAt(t, '2026-12-08T11:00:00Z', '2026-12-09T01:00:00Z');
    assert.equal(store.trialDaysLeft(), 0);
    assert.match(store.nudge().text, /termina hoje/);

    // Às 21h30 os dois instantes já caem no dia 09 em UTC.
    t.mock.timers.setTime(Date.parse('2026-12-09T00:30:00Z'));
    assert.equal(store.trialDaysLeft(), 0);

    // Na véspera às 22h30, em UTC já é o dia 08.
    t.mock.timers.setTime(Date.parse('2026-12-08T01:30:00Z'));
    assert.equal(store.trialDaysLeft(), 1);
});

test('antes da véspera, diz quantos dias faltam, inclusive na virada do ano', (t) => {
    const store = trialAt(t, '2026-12-30T12:00:00Z', '2027-01-02T17:00:00Z');
    assert.equal(store.trialDaysLeft(), 3);
    assert.match(store.nudge().text, /acaba em 3 dias/);
});

test('prazo vencido não fica negativo, e sem prazo não há contagem', (t) => {
    const store = trialAt(t, '2026-12-10T12:00:00Z', '2026-12-08T17:00:00Z');
    assert.equal(store.trialDaysLeft(), 0);

    store.subscription = null;
    assert.equal(store.trialDaysLeft(), null);
});
