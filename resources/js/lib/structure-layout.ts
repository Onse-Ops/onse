import dagre from '@dagrejs/dagre';

export type GraphNode = {
    id: string;
    kind: 'entity' | 'person';
    name: string | null;
    code?: string;
    entityId?: number;
    personId?: number;
    country?: string | null;
    status?: string;
};

export type GraphEdge = {
    id: string;
    source: string;
    target: string;
    percentage: number;
    shareClass: string | null;
};

export const NODE_WIDTH = 220;
export const NODE_HEIGHT = 64;

/**
 * Top-down layout: owners above what they own. Pure, so it is unit-testable.
 */
export function layoutStructure(
    nodes: GraphNode[],
    edges: GraphEdge[],
): Map<string, { x: number; y: number }> {
    const g = new dagre.graphlib.Graph();
    g.setGraph({ rankdir: 'TB', nodesep: 40, ranksep: 80 });
    g.setDefaultEdgeLabel(() => ({}));

    for (const node of nodes) {
        g.setNode(node.id, { width: NODE_WIDTH, height: NODE_HEIGHT });
    }

    for (const edge of edges) {
        if (g.hasNode(edge.source) && g.hasNode(edge.target)) {
            g.setEdge(edge.source, edge.target);
        }
    }

    dagre.layout(g);

    const positions = new Map<string, { x: number; y: number }>();
    for (const id of g.nodes()) {
        const { x, y } = g.node(id);
        positions.set(id, { x: x - NODE_WIDTH / 2, y: y - NODE_HEIGHT / 2 });
    }

    return positions;
}
