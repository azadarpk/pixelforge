import { expect, test } from '@playwright/test';
import { evidence, pixelforge, sql, waitForIdle } from './support';

/** "12.50" (USD per 1M tokens) → millionths of a dollar per 1M tokens, exactly. */
function rateMicro(rate: string): bigint {
    const [whole, fraction = ''] = rate.split('.');
    return BigInt(whole) * 1_000_000n + BigInt(fraction.padEnd(6, '0').slice(0, 6));
}

const TYPES = ['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens'] as const;

test.beforeAll(async () => {
    test.setTimeout(6 * 60_000);
    await waitForIdle();
});

test('14a. every succeeded generation: cost from its own rates, charge = cost × 1.25', async () => {
    const rows = await sql<Record<string, string>>(`select *, rates::text as rates_json from generations where status = 'succeeded'`);
    const wrong: unknown[] = [];
    for (const g of rows) {
        const rates = JSON.parse(g.rates_json) as Record<string, string>;
        // tokens × (USD/1M) = tokens × micro / 1e6 USD/1M … → nanodollars = tokens × micro / 1000
        let scaled = 0n;
        for (const type of TYPES) {
            scaled += BigInt(g[type]) * rateMicro(rates[type]);
        }
        const exact = scaled % 1000n === 0n;
        const cost = scaled / 1000n;
        const charge = (cost * 125n + 99n) / 100n; // × 1.25, rounded up only when inexact
        if (!exact || cost !== BigInt(g.provider_cost_nano) || charge !== BigInt(g.charge_nano)) {
            wrong.push({ id: g.id, expectedCost: cost.toString(), cost: g.provider_cost_nano, expectedCharge: charge.toString(), charge: g.charge_nano });
        }
    }
    evidence('checked', { succeeded: rows.length, wrong });
    expect(rows.length).toBeGreaterThan(0);
    expect(wrong).toEqual([]);
});

test('14b. no generation has two ledger rows of the same type', async () => {
    const duplicates = await sql(`select generation_id, type, count(*) as n from ledger_entries where generation_id is not null group by generation_id, type having count(*) > 1`);
    evidence('duplicates', duplicates);
    expect(duplicates).toEqual([]);
});

test('14c. every failed generation: charge 0 and its reservation released', async () => {
    const failed = await sql<Record<string, string | null>>(`select id, charge_nano, provider_cost_nano from generations where status = 'failed'`);
    const wrong: unknown[] = [];
    for (const g of failed) {
        const ledger = await sql<{ type: string; amount_nano: string }>(`select type, amount_nano from ledger_entries where generation_id = $1`, [g.id]);
        const net = ledger.reduce((sum, e) => sum + BigInt(e.amount_nano), 0n);
        const hasCharge = ledger.some((e) => e.type === 'charge');
        if (g.charge_nano !== '0' || g.provider_cost_nano !== '0' || net !== 0n || hasCharge) {
            wrong.push({ id: g.id, charge: g.charge_nano, cost: g.provider_cost_nano, net: net.toString(), ledger });
        }
    }
    evidence('checked', { failed: failed.length, wrong });
    expect(wrong).toEqual([]);
});

test('14d. every balance equals the sum of that user’s ledger', async () => {
    const mismatches = await sql(`
        select u.id, u.email, u.balance_nano, coalesce(sum(l.amount_nano), 0) as ledger_sum
        from users u left join ledger_entries l on l.user_id = u.id
        group by u.id having u.balance_nano <> coalesce(sum(l.amount_nano), 0)`);
    const users = await sql(`select count(*) as n from users`);
    evidence('checked', { users: users[0].n, mismatches });
    expect(mismatches).toEqual([]);
});

test('14e. today matches GET /v1/usage exactly', async () => {
    const today = new Date().toISOString().slice(0, 10);
    const [ours] = await sql<{ n: string; cost: string }>(
        `select count(*) as n, coalesce(sum(provider_cost_nano), 0) as cost from generations
         where status = 'succeeded' and completed_at >= $1::date and completed_at < $1::date + 1`,
        [today],
    );
    const usage = (await pixelforge(`usage?start_date=${today}&end_date=${today}`)) as { data: { date: string; generations: number; cost_usd: string }[] };
    const theirs = usage.data.find((d) => d.date === today)!;
    const [whole, fraction] = theirs.cost_usd.split('.');
    const theirCost = BigInt(whole) * 1_000_000_000n + BigInt((fraction ?? '').padEnd(9, '0'));
    evidence('today', { date: today, ours: { generations: ours.n, cost_nano: ours.cost }, pixelforge: { generations: theirs.generations, cost_usd: theirs.cost_usd } });

    expect(Number(ours.n)).toBe(theirs.generations);
    expect(BigInt(ours.cost)).toBe(theirCost);
});
