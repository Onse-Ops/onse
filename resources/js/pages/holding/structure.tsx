import { Head, router } from '@inertiajs/react';
import {
    Background,
    Controls,
    Handle,
    MarkerType,
    Position,
    ReactFlow,
    type Edge,
    type Node,
    type NodeProps,
} from '@xyflow/react';
import '@xyflow/react/dist/style.css';
import { Building2, User } from 'lucide-react';
import { useMemo } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/hooks/use-trans';
import { formatPercent } from '@/lib/intl';
import {
    layoutStructure,
    NODE_HEIGHT,
    NODE_WIDTH,
    type GraphEdge,
    type GraphNode,
} from '@/lib/structure-layout';
import { cn } from '@/lib/utils';
import { structure } from '@/routes/holding';
import entities from '@/routes/holding/entities';
import persons from '@/routes/persons';

type Props = {
    graph: { nodes: GraphNode[]; edges: GraphEdge[] };
    date: string;
    showPersons: boolean;
    focusEntityId: number | null;
    canViewPeople: boolean;
};

type NodeData = GraphNode & { focused: boolean; clickable: boolean };

function StructureNode({ data }: NodeProps<Node<NodeData>>) {
    const Icon = data.kind === 'entity' ? Building2 : User;

    return (
        <div
            style={{ width: NODE_WIDTH, height: NODE_HEIGHT }}
            className={cn(
                'flex items-center gap-3 rounded-lg border bg-card px-3 text-card-foreground shadow-sm',
                data.kind === 'person' && 'border-dashed',
                data.focused && 'ring-2 ring-primary',
                data.status && data.status !== 'active' && 'opacity-60',
                data.clickable && 'cursor-pointer hover:bg-accent',
            )}
        >
            <Handle
                type="target"
                position={Position.Top}
                className="!bg-muted-foreground"
            />
            <Icon
                className="size-5 shrink-0 text-muted-foreground"
                aria-hidden
            />
            <div className="min-w-0">
                {data.code && (
                    <div className="font-mono text-xs text-muted-foreground">
                        {data.code}
                    </div>
                )}
                <div className="truncate text-sm font-medium">{data.name}</div>
            </div>
            <Handle
                type="source"
                position={Position.Bottom}
                className="!bg-muted-foreground"
            />
        </div>
    );
}

const nodeTypes = { structure: StructureNode };

export default function Structure({
    graph,
    date,
    showPersons,
    focusEntityId,
    canViewPeople,
}: Props) {
    const { t, locale } = useTrans();

    const { nodes, edges } = useMemo(() => {
        const positions = layoutStructure(graph.nodes, graph.edges);

        const nodes: Node<NodeData>[] = graph.nodes.map((n) => ({
            id: n.id,
            type: 'structure',
            position: positions.get(n.id) ?? { x: 0, y: 0 },
            data: {
                ...n,
                focused:
                    n.entityId !== undefined && n.entityId === focusEntityId,
                clickable: n.kind === 'entity' || canViewPeople,
            },
            draggable: false,
            connectable: false,
        }));

        const edges: Edge[] = graph.edges.map((e) => ({
            id: e.id,
            source: e.source,
            target: e.target,
            label:
                formatPercent(e.percentage, locale) +
                (e.shareClass ? ` · ${e.shareClass}` : ''),
            markerEnd: { type: MarkerType.ArrowClosed },
            labelBgPadding: [6, 2],
            labelBgBorderRadius: 4,
        }));

        return { nodes, edges };
    }, [graph, focusEntityId, canViewPeople, locale]);

    const reload = (next: { date?: string; persons?: boolean }) =>
        router.get(
            structure().url,
            {
                date: next.date ?? date,
                persons: (next.persons ?? showPersons) ? '1' : '0',
            },
            { preserveState: true, replace: true },
        );

    return (
        <>
            <Head title={t('Structure')} />
            <div className="flex h-full flex-1 flex-col gap-4 p-4">
                <PageHeader
                    title={t('Structure')}
                    description={t(
                        'Who owns which entity, as of the selected date. Click a box to open it.',
                    )}
                    actions={
                        <div className="flex flex-wrap items-end gap-4">
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={showPersons}
                                    onCheckedChange={(v) =>
                                        reload({ persons: v === true })
                                    }
                                />
                                {t('Show individual shareholders')}
                            </label>
                            <div className="grid gap-1">
                                <Label htmlFor="as-of" className="text-xs">
                                    {t('As of')}
                                </Label>
                                <Input
                                    id="as-of"
                                    type="date"
                                    className="h-8 w-40"
                                    value={date}
                                    onChange={(e) =>
                                        e.target.value &&
                                        reload({ date: e.target.value })
                                    }
                                />
                            </div>
                        </div>
                    }
                />

                <div className="min-h-[480px] flex-1 overflow-hidden rounded-lg border">
                    {graph.nodes.length === 0 ? (
                        <div className="flex h-full items-center justify-center text-sm text-muted-foreground">
                            {t('No entities yet.')}
                        </div>
                    ) : (
                        <ReactFlow
                            nodes={nodes}
                            edges={edges}
                            nodeTypes={nodeTypes}
                            fitView
                            fitViewOptions={{ padding: 0.2 }}
                            nodesDraggable={false}
                            nodesConnectable={false}
                            proOptions={{ hideAttribution: true }}
                            onNodeClick={(_, node) => {
                                const data = node.data as NodeData;
                                if (data.kind === 'entity' && data.entityId) {
                                    router.visit(
                                        entities.show(data.entityId).url,
                                    );
                                } else if (
                                    data.kind === 'person' &&
                                    data.personId &&
                                    canViewPeople
                                ) {
                                    router.visit(
                                        persons.show(data.personId).url,
                                    );
                                }
                            }}
                        >
                            <Background />
                            <Controls showInteractive={false} />
                        </ReactFlow>
                    )}
                </div>
            </div>
        </>
    );
}

Structure.layout = {
    breadcrumbs: [{ title: 'Structure', href: structure() }],
};
