/**
 * Format a numeric value as Argentine Peso (ARS) currency.
 */
export const formatCurrency = (amount, decimals = null) => {
    const num = Number(amount) || 0;
    const minDigits = decimals !== null ? decimals : (num % 1 === 0 ? 0 : 2);
    const maxDigits = decimals !== null ? decimals : 2;
    return new Intl.NumberFormat('es-AR', {
        style: 'currency',
        currency: 'ARS',
        minimumFractionDigits: minDigits,
        maximumFractionDigits: Math.max(minDigits, maxDigits),
    }).format(num);
};

/**
 * Parse an ARS-formatted currency string (e.g. "$15.000,50") or raw number into a float.
 */
export const cleanCurrency = (val, fallback = 0) => {
    if (val === '' || val === null || val === undefined) return fallback;
    if (typeof val === 'number') return Number.isNaN(val) ? fallback : val;

    const str = String(val).trim();
    if (!str) return fallback;

    if (str.startsWith('$') || str.includes(',')) {
        const parsed = parseFloat(str.replace(/[$.]/g, '').replace(',', '.'));
        return Number.isNaN(parsed) ? fallback : parsed;
    }

    if ((str.match(/\./g) || []).length > 1) {
        const parsed = parseFloat(str.replace(/\./g, ''));
        return Number.isNaN(parsed) ? fallback : parsed;
    }

    const parsed = parseFloat(str);
    return Number.isNaN(parsed) ? fallback : parsed;
};

export const formatDate = (dateString) => {
    if (!dateString) return '';
    const date = new Date(dateString);
    return date.toLocaleString('es-AR', {
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
    });
};
