export type PayrollTotal = {
    currency: string;
    gross: string;
    net: string;
    employerTax: string;
};

export function statusVariant(
    status: string,
): 'secondary' | 'outline' | 'default' {
    return status === 'paid'
        ? 'secondary'
        : status === 'approved'
          ? 'default'
          : 'outline';
}
