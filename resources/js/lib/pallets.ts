/** PalletCalculator's result for a PO (App\Services\Purchasing\Pallets\PalletCalculator). */
export interface PalletCheck {
    spec: { id: number; name: string; layers: number } | null;
    min_pallets: number;
    required_layers: number;
    types: {
        id: number;
        name: string;
        cartons_per_layer: number;
        cartons: number;
        full_layers: number;
        part_cartons: number;
        to_finish: number;
    }[];
    products: {
        product_id: number;
        layer_type_id: number;
        cartons: number;
        carton_unit: { id: number; name: string; base_qty: number; purchasable: boolean };
    }[];
    total_cartons: number;
    full_layers: number;
    part_layers: number;
    pallets: number;
    free_layers: number;
    status: 'met' | 'not_met' | 'unconfirmed';
    problems: { product_id: number | null; sku: string | null; name: string | null; message: string }[];
    missing: string[];
    warnings: string[];
}

/** Set on a PO made from reorder suggestions when the supplier's pallet minimum needed a top-up (PalletFill::topUp). */
export interface PalletTopUp {
    status: 'filled' | 'not_filled';
    cartons: number;
    reasons: string[];
}

/** What was suggested for a PO line and what was added to fill the pallet, as it was then. */
export type LineSuggestion = {
    suggested_packs: number;
    pack: string;
    suggested_base: number;
    added_cartons: number;
    added_base: number;
    cover_weeks: number | null;
    limit_weeks: number;
    over_cover: boolean;
};

export interface PalletLineProduct {
    id: number;
    sku: string;
    name: string;
    base_unit: string;
    avg_cost: string;
    units: { id: number; name: string; base_qty: number; purchasable: boolean }[];
}

export interface PalletFill {
    free_layers: number;
    manual: boolean;
    products: {
        product: PalletLineProduct;
        product_unit_id: number;
        unit_cost: string;
        tax_rate: number;
        packs_per_carton: number;
        layer_type: string;
        cartons_per_layer: number;
        available: number;
        on_order: number;
        daily: number;
        cover_days: number | null;
        suggested_cartons: number;
    }[];
}

/** POST JSON with the session's CSRF token. Throws on anything but a 2xx. */
export async function postJson<T>(url: string, body: unknown): Promise<T> {
    const xsrf = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/)?.[1] ?? '';
    const res = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(xsrf) },
        body: JSON.stringify(body),
    });
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    return res.json();
}
