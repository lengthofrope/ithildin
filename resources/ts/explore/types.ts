export type ExploreNode = { id: string; label: string; name: string | null; details: Record<string, unknown> };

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

/**
 * The text to show for a node: its name, or its id when it has none.
 */
export function displayName(node: ExploreNode): string {
    return node.name ?? node.id;
}
