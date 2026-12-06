export type ExploreNode = { id: string; label: string; name: string; details: Record<string, unknown> };

export type ExploreEdge = {
    id: string;
    type: string;
    from: string;
    to: string;
    origin: string;
    valid_from: string | null;
    valid_to: string | null;
    source_note_id: string | null;
};

export type GraphSlice = { node: ExploreNode | null; nodes: ExploreNode[]; edges: ExploreEdge[]; cut: boolean };
