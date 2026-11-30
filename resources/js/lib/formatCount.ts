const pluralRules = new Intl.PluralRules('ru-RU');

/** The word form agreeing with `count`: [1 заявка, 2 заявки, 5 заявок]. */
export function pluralForm(
    count: number,
    forms: readonly [string, string, string],
): string {
    const category = pluralRules.select(count);
    return forms[category === 'one' ? 0 : category === 'few' ? 1 : 2];
}

export function formatCount(
    count: number,
    forms: readonly [string, string, string],
): string {
    return `${count} ${pluralForm(count, forms)}`;
}
