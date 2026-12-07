export type AvailabilityEquipment = {
    id: string;
    asset_tag: string;
    name: string;
    image_url: string | null;
    category: string | null;
    location: string | null;
};

/** Free equipment of one type (same category, manufacturer and model), units in the order they are taken. */
export type AvailabilityEquipmentGroup = {
    key: string;
    category: string | null;
    /** What the unit names have in common ("Caméra cinéma"), when they share a prefix. */
    name: string | null;
    manufacturer: string | null;
    model: string | null;
    image_url: string | null;
    available_count: number;
    items: AvailabilityEquipment[];
};
