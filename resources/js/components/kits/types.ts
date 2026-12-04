/** Slim equipment row offered in the kit form (`KitController::equipmentOptions`). */
export type KitMemberOption = {
    id: string;
    asset_tag: string;
    name: string;
    thumbnail_url: string | null;
    /** The kit the equipment currently belongs to, if any. */
    kit: { id: string; name: string } | null;
};
