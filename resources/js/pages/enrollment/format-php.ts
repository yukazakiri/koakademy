const phpCurrency = new Intl.NumberFormat("en-PH", {
    style: "currency",
    currency: "PHP",
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

export function formatPhp(amount: number): string {
    return phpCurrency.format(amount);
}
