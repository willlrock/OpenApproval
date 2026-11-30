export interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

/** Laravel LengthAwarePaginator as Inertia receives it. */
export interface PaginatedData<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page?: number;
    total: number;
    links: PaginationLink[];
}
