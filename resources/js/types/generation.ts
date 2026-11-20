// Shapes of the presentation-ready data sent by GenerationPresenter.
// Money arrives as formatted strings: the front end never does money arithmetic.

export type PriceRange = {
    min: string;
    max: string;
    display: string;
    exact: string;
};

export type EstimateLine = {
    type: string;
    label: string;
    tokens: string;
    price: PriceRange;
};

export type Estimate = {
    price: PriceRange;
    breakdown: EstimateLine[];
    can_afford: boolean;
};

export type GenerationStatus =
    | 'submitting'
    | 'queued'
    | 'processing'
    | 'succeeded'
    | 'failed';

export type Generation = {
    id: number;
    prompt: string;
    size: string;
    quality: string;
    reference_count: number;
    status: GenerationStatus;
    status_label: string;
    status_hint: string | null;
    is_final: boolean;
    estimate: PriceRange;
    charge: { display: string; exact: string } | null;
    tokens: { label: string; count: string }[];
    image_url: string | null;
    image_expired: boolean;
    error_message: string | null;
    created_at: string;
    completed_at: string | null;
};

export type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};
