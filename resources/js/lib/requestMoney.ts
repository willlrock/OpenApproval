const MAX_CENTS = 999999999999999n;
const OVER_LIMIT_CENTS = Number(MAX_CENTS + 1n);

/** Canonical decimal arithmetic shared by persisted values and draft previews. */
export function lineAmountCents(
    quantity: number | string,
    price: number | string,
): number {
    const scaled = (
        value: number | string,
        decimals: number,
    ): bigint | null => {
        const text = value === '' || value == null ? '0' : String(value);
        const match = text.match(/^([+-]?)(\d*)(?:\.(\d*))?$/);
        if (
            !match ||
            (!match[2] && !match[3]) ||
            (match[3]?.length ?? 0) > decimals
        )
            return null;
        const result =
            BigInt(match[2] || '0') * 10n ** BigInt(decimals) +
            BigInt((match[3] || '').padEnd(decimals, '0') || '0');
        return match[1] === '-' ? -result : result;
    };
    const units = scaled(quantity, 3);
    const cents = scaled(price, 2);
    if (units === null || cents === null) return NaN;
    if (units < 0n || cents < 0n) return NaN;
    // RequestAmount uses the same sentinel when bounded inputs or the line
    // exceed the workflow limit. Never expose an unsafe integer as cents.
    if (units > 100000000000n || cents > 100000000000n) return OVER_LIMIT_CENTS;
    const total = (units * cents + 500n) / 1000n;
    return total > MAX_CENTS ? OVER_LIMIT_CENTS : Number(total);
}

export function itemsAmount(
    items: { quantity: number | string; price_per_unit: number | string }[],
): number {
    return (
        items.reduce(
            (sum, item) =>
                sum + lineAmountCents(item.quantity, item.price_per_unit),
            0,
        ) / 100
    );
}

export function paymentProgress(
    paid: number | string,
    total: number | string | null,
): number {
    const cents = Math.round(Number(total) * 100);
    return cents > 0
        ? Math.max(
              0,
              Math.min(
                  100,
                  Math.round((Math.round(Number(paid) * 100) * 100) / cents),
              ),
          )
        : 0;
}
