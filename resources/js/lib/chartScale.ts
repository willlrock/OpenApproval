const compact = new Intl.NumberFormat('ru-RU', {
    notation: 'compact',
    maximumFractionDigits: 1,
});

/** Axis tick: in full under 10 000, compact above («25 тыс.», «1,2 млн»). */
export function compactNumber(value: number): string {
    return Math.abs(value) < 10_000
        ? value.toLocaleString('ru-RU')
        : compact.format(value);
}

/**
 * A rounded axis maximum and its ticks (1, 2, 2.5 or 5 × 10ⁿ per step), so
 * gridlines fall on clean numbers. An all-zero chart keeps a 0–1 axis.
 */
export function niceScale(
    value: number,
    tickCount = 4,
): { max: number; ticks: number[] } {
    if (!(value > 0)) return { max: 1, ticks: [0, 1] };
    const rough = value / tickCount;
    const power = 10 ** Math.floor(Math.log10(rough));
    const step = [1, 2, 2.5, 5, 10].find((m) => m * power >= rough)! * power;
    const max = Math.ceil(value / step) * step;
    const ticks: number[] = [];
    for (let tick = 0; tick <= max + step / 2; tick += step) {
        ticks.push(Math.round(tick * 1e6) / 1e6);
    }
    return { max, ticks };
}
