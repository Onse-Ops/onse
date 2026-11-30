import { describe, expect, it } from 'vite-plus/test';
import {
    layoutStructure,
    type GraphEdge,
    type GraphNode,
} from './structure-layout';

const node = (id: string): GraphNode => ({ id, kind: 'entity', name: id });
const edge = (source: string, target: string): GraphEdge => ({
    id: `${source}-${target}`,
    source,
    target,
    percentage: 100,
    shareClass: null,
});

describe('layoutStructure', () => {
    it('places owners above what they own', () => {
        const pos = layoutStructure(
            [node('hold'), node('sub'), node('subsub')],
            [edge('hold', 'sub'), edge('sub', 'subsub')],
        );

        expect(pos.get('hold')!.y).toBeLessThan(pos.get('sub')!.y);
        expect(pos.get('sub')!.y).toBeLessThan(pos.get('subsub')!.y);
    });

    it('ignores edges to nodes that are not shown', () => {
        const pos = layoutStructure([node('a')], [edge('hidden', 'a')]);

        expect([...pos.keys()]).toEqual(['a']);
    });
});
