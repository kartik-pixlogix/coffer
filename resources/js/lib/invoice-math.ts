import { foreignToPaise } from '@/lib/format';
import type { Supply } from '@/types/invoicing';

/**
 * The editor's live totals, worked out the way App\Services\Invoicing\BillingMath does on save
 * (D166): taxable = quantity × price to the paisa; tax per line at its rate, CGST and SGST each
 * at half the rate rounded separately, IGST at the full rate, nil on an export under LUT. A
 * foreign-currency line (D173) is priced in its currency and turned into rupees at the rate;
 * an export with IGST (D174) carries IGST on the rupee value. The server's figures post.
 */

export type DraftLine = {
    key: string;
    description: string;
    hsnSac: string;
    unit: string;
    quantity: string;
    /** The price per unit in the document's currency (paise, or cents for USD…). */
    unitPaise: number | null;
    rateBps: number;
};

export type PricedLine = {
    /** In the document's currency (equals taxable for a rupee document). */
    foreign: number;
    taxable: number;
    cgst: number;
    sgst: number;
    igst: number;
};

/** "1.5" → 1500 thousandths; null when it isn't a quantity. */
export function quantityMilli(text: string): number | null {
    const match = /^(\d{1,9})(?:\.(\d{1,3}))?$/.exec(text.trim());

    if (!match) {
        return null;
    }

    return Number(match[1]) * 1000 + Number((match[2] ?? '').padEnd(3, '0'));
}

export function priceLine(
    line: DraftLine,
    supply: Supply,
    charges: boolean,
    rateMicro: number | null = null,
    exportIgst = false,
): PricedLine {
    const milli = quantityMilli(line.quantity) ?? 0;
    const foreign = Math.round((milli * (line.unitPaise ?? 0)) / 1000);
    const taxable =
        rateMicro === null ? foreign : foreignToPaise(foreign, rateMicro);
    const rate = charges ? line.rateBps : 0;
    const part = (parts: number) =>
        Math.round((taxable * rate) / (10000 * parts));

    if (supply === 'export') {
        return {
            foreign,
            taxable,
            cgst: 0,
            sgst: 0,
            igst: exportIgst ? part(1) : 0,
        };
    }

    return supply === 'intra'
        ? { foreign, taxable, cgst: part(2), sgst: part(2), igst: 0 }
        : { foreign, taxable, cgst: 0, sgst: 0, igst: part(1) };
}

export function totals(lines: PricedLine[]) {
    const sum = (k: keyof PricedLine) => lines.reduce((s, l) => s + l[k], 0);
    const taxable = sum('taxable');
    const cgst = sum('cgst');
    const sgst = sum('sgst');
    const igst = sum('igst');

    return {
        foreign: sum('foreign'),
        taxable,
        cgst,
        sgst,
        igst,
        total: taxable + cgst + sgst + igst,
    };
}

let counter = 0;

export function blankLine(rateBps: number): DraftLine {
    counter += 1;

    return {
        key: `new-${counter}`,
        description: '',
        hsnSac: '',
        unit: '',
        quantity: '1',
        unitPaise: null,
        rateBps,
    };
}

/** ISO date `days` after another. */
export function addDays(iso: string, days: number): string {
    const [y, m, d] = iso.split('-').map(Number);
    const date = new Date(Date.UTC(y, m - 1, d + days));

    return date.toISOString().slice(0, 10);
}
