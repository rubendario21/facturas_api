export type Plan = 'monthly' | 'annual';
export type SubscriptionStatus = 'exenta' | 'activa' | 'por_vencer' | 'en_gracia' | 'vencida' | 'nueva';

export interface SubscriptionState {
    status: SubscriptionStatus;
    status_label: string;
    blocked: boolean;
    is_new: boolean;
    plan: Plan | null;
    ends_on: string | null;
    days_left: number | null;
    exempt: boolean;
    activated_at: string | null;
    onboarding_pending: boolean;
    /** Puede guardar los datos del negocio (activa, o con el pago en revisión). */
    can_configure?: boolean;
    special_discount: SpecialDiscount | null;
}

/** Descuento especial negociado con un negocio (además de la oferta). */
export interface SpecialDiscount {
    type: 'percent' | 'fixed';
    value: number;
    until: string | null;
    note: string;
    label: string;
}

export interface Quote {
    plan: Plan;
    plan_label: string;
    base_amount: number;
    discount_amount: number;
    offer_discount?: number;
    special_amount?: number;
    amount_due: number;
    offer: { id: number; name: string; ends_on: string } | null;
    special?: SpecialDiscount | null;
}

export type ReadStatus = 'match' | 'mismatch' | 'unreadable' | 'error';

export interface SubscriptionPayment {
    id: number;
    business_id: number;
    business_name: string | null;
    plan: Plan;
    plan_label: string;
    base_amount: number;
    discount_amount: number;
    amount_due: number;
    offer_name: string | null;
    is_new_client: boolean;
    proof_mime: string;
    read_status: ReadStatus;
    read_amount: number | null;
    read_detail: string;
    status: 'pending' | 'approved' | 'rejected';
    submitted_by: string | null;
    submitted_at: string;
    processed_at: string | null;
    process_note: string;
    period_start: string | null;
    period_end: string | null;
}

export interface MySubscription {
    is_admin: boolean;
    can_pay?: boolean;
    subscription: SubscriptionState;
    business?: { id: number; name: string };
    quotes?: Record<Plan, Quote>;
    payment?: { key: string; holder: string; has_qr: boolean; qr_mime: string | null };
    payments?: SubscriptionPayment[];
}

export interface BusinessSubscription extends SubscriptionState {
    id: number;
    name: string;
    business_active: boolean;
    pending_payments: number;
    last_paid_at: string | null;
}

export interface Overview {
    summary: {
        active: number;
        expiring: number;
        inactive: number;
        pending_payments: number;
        by_status: Record<SubscriptionStatus, number>;
    };
    businesses: BusinessSubscription[];
}

export interface Settings {
    monthly_price: number;
    annual_price: number;
    grace_days: number;
    warn_days: number;
    payment_key: string;
    payment_holder: string;
    has_qr: boolean;
    qr_mime: string | null;
}

export interface Offer {
    id: number;
    name: string;
    discount_type: 'percent' | 'fixed';
    discount_value: number;
    applies_to: 'all' | 'new' | 'existing';
    plan: 'both' | Plan;
    starts_on: string;
    ends_on: string;
    active: boolean;
    current: boolean;
}

export interface SessionUser {
    id: number;
    name: string;
    username: string;
    is_superadmin: boolean;
    web_access: boolean;
    role: 'admin' | 'member';
    role_name: string;
    permissions: string[];
}

export interface Me {
    user: SessionUser;
    business: { id: number; name: string };
    businesses: { id: number; name: string; role: string; role_name: string }[];
    subscription: SubscriptionState;
}
