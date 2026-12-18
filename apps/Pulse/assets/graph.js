import dagre from '@dagrejs/dagre';

const SVG = 'http://www.w3.org/2000/svg';
const START_SCALE = 0.9;
const MIN_READABLE_SCALE = 0.8;
const MIN_READABLE_SCALE_OF_SERVICES = 0.7;
const MIN_READABLE_SCALE_OF_A_COMPACT_PATH = 0.76;
const MAX_START_SCALE = 1.25;
const MAX_START_SCALE_ALONE = 1.7;
const STEPS_LEFT_OF_THE_FOLLOWED_NODE = 2;
const LABEL_FONT = 13;
const PORT_HEIGHT = 34;
const LEAD = 22;
const ROOMY = {nodesep: 28, edgesep: 16, ranksep: 46, marginx: 28, marginy: 34, box: {side: 14, top: 26, bottom: 12}, group: {side: 16, top: 24, bottom: 14},};
const COMPACT = {nodesep: 16, edgesep: 8, ranksep: 24, marginx: 8, marginy: 24, box: {side: 8, top: 24, bottom: 8}, group: {side: 6, top: 24, bottom: 12},};
const HUB_KINDS = ['channel', 'distributedBus'];
const HUB_ABOVE_ARROWS = 4;
const HUBS_ABOVE_NODES = 40;
const ONLY_TRACE_ABOVE_NODES = 40;
const UNDER_THE_CONTROLS = 46;
const LAYOUTS = [{acyclicer: 'greedy'}, {}, {ranker: 'longest-path'}];
const FOLLOWED_LAYOUTS = [{}, {acyclicer: 'greedy'}, {ranker: 'longest-path'}];

const pen = document.createElement('canvas').getContext('2d');
const labelWidth = (text) => {
    pen.font = `600 ${LABEL_FONT}px ${getComputedStyle(document.body).fontFamily}`;

    return Math.ceil(pen.measureText(text).width) + 14;
};

const breakable = (text) => text.split(/(?<=[._:\\])(?=[^._:\\])|(?<=[a-z0-9])(?=[A-Z])/).flatMap((part, index) => index === 0 ? [part] : [document.createElement('wbr'), part]);

const compacted = (diagram) => {
    diagram.classList.add('diagram-compact');
    diagram.querySelectorAll('[data-diagram-label], [data-diagram-secondary]').forEach((label) => label.replaceChildren(...breakable(label.textContent)));
    diagram.querySelectorAll('[data-diagram-box]:not([data-focused])').forEach((box) => {
        const kind = document.createElement('span');
        kind.className = 'db-kind';
        kind.textContent = box.querySelector('.db-kind').textContent;
        const note = box.querySelector('[data-diagram-box-note]');
        box.querySelectorAll('[data-diagram-node]').forEach((node) => {
            const owner = document.createElement('span');
            owner.className = 'dn-owner-line';
            owner.dataset.diagramOwner = '';
            owner.append(kind.cloneNode(true), ' ', ...breakable(box.dataset.title));
            if (note) { owner.title = note.textContent; }
            (node.querySelector('[data-diagram-main]') || node).append(owner);
        });
    });
};

const followedNodesOf = (stage) => {
    const marked = stage.querySelector('[data-focused]:not([hidden])') || stage.querySelector('[aria-current]:not([hidden])');
    if (marked === null) {
        return [];
    }
    const node = marked.closest('[data-diagram-node]');

    return node ? [node] : [...(marked.closest('[data-diagram-box]')?.querySelectorAll('[data-diagram-node]:not([hidden])') ?? [])];
};

const startingLeftOf = (followed, nodes, edges) => {
    const distance = new Map(followed.map((node) => [node.dataset.diagramNode, 0]));
    for (let steps = 1; steps <= STEPS_LEFT_OF_THE_FOLLOWED_NODE; steps++) {
        edges.filter((edge) => distance.get(edge.dataset.to) === steps - 1 && !distance.has(edge.dataset.from)).forEach((edge) => distance.set(edge.dataset.from, steps));
    }

    return [...nodes].sort((one, other) => (distance.get(other.dataset.diagramNode) ?? -1) - (distance.get(one.dataset.diagramNode) ?? -1));
};

const throughTheLabel = (points, label) => {
    const at = label === null ? -1 : points.findIndex((point) => Math.abs(point.x - label.x) < 1 && Math.abs(point.y - label.y) < 1);
    if (at <= 0 || at === points.length - 1) {
        return points;
    }
    const reach = (points[at + 1].x >= points[at - 1].x ? 1 : -1) * (label.width / 2 + 6);

    return [...points.slice(0, at), {x: label.x - reach, y: label.y}, {x: label.x + reach, y: label.y}, ...points.slice(at + 1)];
};

const portsOf = (node) => {
    const sides = {left: [], right: []};
    const edgeOf = {left: node.x - node.width / 2, right: node.x + node.width / 2};

    return {
        take: (points, end) => {
            const beside = end === 'start' ? points[1] : points[points.length - 2];
            const side = beside.x < edgeOf.left - 4 ? 'left' : (beside.x > edgeOf.right + 4 ? 'right' : null);
            if (side !== null) {
                sides[side].push({points, end, beside});
            }
        },
        spread: () => Object.entries(sides).forEach(([side, lines]) => lines.sort((one, other) => one.beside.y - other.beside.y).forEach(({points, end, beside}, index) => {
            const port = {x: edgeOf[side], y: node.y - node.height / 2 + node.height * (index + 1) / (lines.length + 1)};
            const lead = {x: port.x + (side === 'left' ? -1 : 1) * Math.min(LEAD, Math.abs(beside.x - port.x) / 2), y: port.y};
            if (end === 'start') {
                points.splice(0, 1, port, lead);
            } else {
                points.splice(points.length - 1, 1, lead, port);
            }
        })),
    };
};

const around = (rects, padding) => {
    const left = Math.min(...rects.map((rect) => rect.left)) - padding.side;
    const top = Math.min(...rects.map((rect) => rect.top)) - padding.top;

    return {left, top, right: Math.max(...rects.map((rect) => rect.right)) + padding.side, bottom: Math.max(...rects.map((rect) => rect.bottom)) + padding.bottom};
};
const styleOf = (rect) => `left:${rect.left}px;top:${rect.top}px;width:${rect.right - rect.left}px;height:${rect.bottom - rect.top}px`;

const pathThrough = (points) => {
    if (points.length < 3) {
        return 'M' + points.map((point) => `${point.x} ${point.y}`).join('L');
    }
    let path = `M${points[0].x} ${points[0].y}`;
    for (let index = 1; index < points.length - 1; index++) {
        const end = index === points.length - 2 ? points[index + 1] : {x: (points[index].x + points[index + 1].x) / 2, y: (points[index].y + points[index + 1].y) / 2};
        path += `Q${points[index].x} ${points[index].y} ${end.x} ${end.y}`;
    }

    return path;
};

const element = (name, attributes = {}, text = null) => {
    const created = document.createElementNS(SVG, name);
    Object.entries(attributes).forEach(([key, value]) => created.setAttribute(key, value));
    if (text !== null) {
        created.textContent = text;
    }

    return created;
};

const layout = (diagram, onlyTrace = false) => {
    const stage = diagram.querySelector('[data-diagram-stage]');
    stage.querySelectorAll('.dg-frame, .db-frame, .diagram-arrows').forEach((drawn) => drawn.remove());
    const every = [...stage.querySelectorAll('[data-diagram-node]')];
    every.forEach((node) => { node.hidden = onlyTrace && !node.hasAttribute('data-trace-state') && !node.hasAttribute('data-failed-message'); });
    const nodes = every.filter((node) => !node.hidden);
    if (nodes.length === 0) {
        return null;
    }
    diagram.classList.add('diagram-ready');
    const compact = diagram.classList.contains('diagram-compact');
    const spacing = compact ? COMPACT : ROOMY;
    const labelled = !compact && nodes.length <= HUBS_ABOVE_NODES;
    const groups = [...stage.querySelectorAll('[data-diagram-group]')];
    const boxes = [...stage.querySelectorAll(compact ? '[data-diagram-box][data-focused]' : '[data-diagram-box]')];
    const edges = [...diagram.querySelectorAll('[data-diagram-edge]')];
    stage.querySelectorAll('[data-diagram-arrives]').forEach((tag) => tag.remove());
    if (compact) {
        const drawn = new Set(nodes.map((node) => node.dataset.diagramNode));
        nodes.forEach((node) => {
            const arriving = edges.filter((edge) => edge.dataset.to === node.dataset.diagramNode && drawn.has(edge.dataset.from) && edge.dataset.label !== '');
            if (arriving.length === 0) {
                return;
            }
            const tag = document.createElement('span');
            tag.className = 'dn-arrives' + (arriving.every((edge) => edge.hasAttribute('data-between-services')) ? ' dn-arrives-between' : (arriving.every((edge) => edge.dataset.arrow === 'thick') ? ' dn-arrives-async' : ''));
            tag.dataset.diagramArrives = '';
            tag.setAttribute('aria-hidden', 'true');
            tag.textContent = [...new Set(arriving.map((edge) => edge.dataset.label))].join(', ') + ' →';
            tag.title = 'How the arrows arrive at this node';
            node.append(tag);
        });
    }
    const followed = followedNodesOf(stage);
    const ordered = followed.length === 0 ? nodes : startingLeftOf(followed, nodes, edges);
    nodes.filter((node) => node.dataset.kind === 'service').forEach((node) => {
        const id = node.dataset.diagramNode;
        const partners = {};
        edges.filter((edge) => edge.dataset.from === id || edge.dataset.to === id).forEach((edge) => { const partner = edge.dataset.from === id ? edge.dataset.to : edge.dataset.from; partners[partner] = (partners[partner] || 0) + 1; });
        node.style.minHeight = (Math.max(0, ...Object.values(partners)) + 1) * PORT_HEIGHT + 'px';
    });
    const laidOutWith = (variant) => {
        const graph = new dagre.graphlib.Graph({compound: true, multigraph: true});
        graph.setGraph({rankdir: 'LR', nodesep: spacing.nodesep, edgesep: spacing.edgesep, ranksep: labelled || compact ? spacing.ranksep : 70, marginx: spacing.marginx, marginy: spacing.marginy, ...variant});
        graph.setDefaultEdgeLabel(() => ({}));
        groups.forEach((group) => {
            graph.setNode('group:' + group.dataset.diagramGroup, {});
            group.querySelectorAll('[data-diagram-node]:not([hidden])').forEach((node) => graph.setParent(node.dataset.diagramNode, 'group:' + group.dataset.diagramGroup));
        });
        boxes.forEach((box) => {
            const inside = [...box.querySelectorAll('[data-diagram-node]:not([hidden])')];
            if (inside.length === 0) {
                return;
            }
            graph.setNode('box:' + box.dataset.diagramBox, {});
            graph.setParent('box:' + box.dataset.diagramBox, 'group:' + box.closest('[data-diagram-group]').dataset.diagramGroup);
            inside.forEach((node) => graph.setParent(node.dataset.diagramNode, 'box:' + box.dataset.diagramBox));
        });
        ordered.forEach((node) => graph.setNode(node.dataset.diagramNode, {width: node.offsetWidth, height: node.offsetHeight}));
        groups.forEach((group) => { if (graph.children('group:' + group.dataset.diagramGroup).length === 0) { graph.removeNode('group:' + group.dataset.diagramGroup); } });
        const degree = {};
        edges.filter((edge) => graph.hasNode(edge.dataset.from) && graph.hasNode(edge.dataset.to)).forEach((edge) => [edge.dataset.from, edge.dataset.to].forEach((id) => { degree[id] = (degree[id] || 0) + 1; }));
        const hubs = new Set(nodes.length <= HUBS_ABOVE_NODES ? [] : nodes.filter((node) => HUB_KINDS.includes(node.dataset.kind) && (degree[node.dataset.diagramNode] || 0) > HUB_ABOVE_ARROWS).map((node) => node.dataset.diagramNode));
        const sideEdges = [];
        edges.forEach((edge, index) => {
            if (!graph.hasNode(edge.dataset.from) || !graph.hasNode(edge.dataset.to)) {
                return;
            }
            if (hubs.has(edge.dataset.from) || hubs.has(edge.dataset.to)) {
                sideEdges.push(edge);
            } else {
                graph.setEdge(edge.dataset.from, edge.dataset.to, labelled && edge.dataset.label !== '' ? {index, width: labelWidth(edge.dataset.label), height: 24, labelpos: 'c'} : {index}, 'edge' + index);
            }
        });
        dagre.layout(graph);

        return {graph, sideEdges};
    };
    let laidOut = null;
    for (const variant of followed.length === 0 ? LAYOUTS : FOLLOWED_LAYOUTS) {
        try {
            laidOut = laidOutWith(variant);
            break;
        } catch (error) {
            laidOut = null;
        }
    }
    if (laidOut === null) {
        diagram.classList.remove('diagram-ready');
        every.forEach((node) => { node.hidden = false; });
        return null;
    }
    const {graph, sideEdges} = laidOut;
    if (nodes.some((node) => !Number.isFinite(graph.node(node.dataset.diagramNode).x) || !Number.isFinite(graph.node(node.dataset.diagramNode).y))) {
        diagram.classList.remove('diagram-ready');
        every.forEach((node) => { node.hidden = false; });
        return null;
    }

    const size = graph.graph();
    stage.style.width = size.width + 'px';
    stage.style.height = size.height + 'px';
    nodes.forEach((node) => {
        const placed = graph.node(node.dataset.diagramNode);
        node.style.left = (placed.x - placed.width / 2) + 'px';
        node.style.top = (placed.y - placed.height / 2) + 'px';
    });
    const rectOf = (node) => { const placed = graph.node(node.dataset.diagramNode); return {left: placed.x - placed.width / 2, top: placed.y - placed.height / 2, right: placed.x + placed.width / 2, bottom: placed.y + placed.height / 2}; };
    const drawnIn = (part) => [...part.querySelectorAll('[data-diagram-node]:not([hidden])')];
    const boxRects = new Map();
    boxes.forEach((box) => {
        const inside = drawnIn(box);
        if (inside.length === 0) {
            return;
        }
        const placed = graph.node('box:' + box.dataset.diagramBox);
        const frame = document.createElement('div');
        frame.className = 'db-frame';
        if (box.hasAttribute('data-focused')) { frame.dataset.focused = ''; }
        if (box.hasAttribute('data-greyed')) { frame.dataset.greyed = ''; }
        const source = box.querySelector('[data-diagram-box-title]');
        const title = document.createElement(source.hasAttribute('href') ? 'a' : 'span');
        title.className = 'db-title';
        title.innerHTML = source.innerHTML;
        if (source.hasAttribute('href')) {
            title.href = source.getAttribute('href');
            title.title = source.getAttribute('title') || '';
            title.draggable = false;
            title.tabIndex = -1;
        }
        title.setAttribute('aria-hidden', 'true');
        const note = box.querySelector('[data-diagram-box-note]');
        if (note) {
            title.append(' · ' + note.textContent);
        }
        frame.append(title);
        stage.append(frame);
        const rect = around(inside.map(rectOf), spacing.box);
        const missing = title.offsetWidth + 24 - (rect.right - rect.left);
        if (missing > 0) {
            rect.left = Math.max(rect.left - missing / 2, Math.min(rect.left, placed.x - placed.width / 2));
            rect.right = Math.max(rect.right, Math.min(rect.left + title.offsetWidth + 24, placed.x + placed.width / 2));
        }
        frame.style.cssText = styleOf(rect);
        boxRects.set(box, rect);
    });
    groups.forEach((group) => {
        const loose = drawnIn(group).filter((node) => !boxRects.has(node.closest('[data-diagram-box]')));
        const inside = [...loose.map(rectOf), ...[...group.querySelectorAll('[data-diagram-box]')].filter((box) => boxRects.has(box)).map((box) => boxRects.get(box))];
        if (inside.length === 0) {
            return;
        }
        const frame = document.createElement('div');
        frame.className = 'dg-frame ' + [...group.classList].filter((name) => name.startsWith('svc-')).join(' ');
        frame.style.cssText = styleOf(around(inside, spacing.group));
        const title = document.createElement('span');
        title.textContent = group.dataset.service + (group.dataset.laneNote ? ' · ' + group.dataset.laneNote : '');
        title.setAttribute('aria-hidden', 'true');
        frame.append(title);
        stage.prepend(frame);
    });

    const svg = element('svg', {class: 'diagram-arrows', width: size.width, height: size.height, 'aria-hidden': 'true', focusable: 'false'});
    const defs = element('defs');
    const marker = element('marker', {id: 'diagram-arrow-' + Math.random().toString(36).slice(2), viewBox: '0 0 8 8', refX: '7', refY: '4', markerWidth: '13', markerHeight: '13', markerUnits: 'userSpaceOnUse', orient: 'auto-start-reverse'});
    marker.append(element('path', {d: 'M0 0L8 4L0 8z', fill: 'context-stroke'}));
    defs.append(marker);
    svg.append(defs);
    const draw = (edge, points, extra = '', labelAt = null) => {
        const highlighted = edge.hasAttribute('data-highlighted');
        const change = edge.dataset.change ? ` da-${edge.dataset.change}` : '';
        const path = element('path', {class: `da da-${edge.dataset.arrow}${edge.hasAttribute('data-between-services') ? ' da-between' : ''}${highlighted ? ' da-crossed' : ''}${change}${extra}`, d: pathThrough(points), 'marker-end': `url(#${marker.id})`, 'data-from': edge.dataset.from, 'data-to': edge.dataset.to});
        const through = edge.dataset.via ? `Through channel ${edge.dataset.via}` : null;
        if (through) {
            path.append(element('title', {}, through));
            path.classList.add('da-via');
        }
        svg.append(path);
        if (edge.dataset.label !== '' && !compact) {
            const middle = points[Math.floor(points.length / 2)];
            const before = points[Math.max(0, Math.floor(points.length / 2) - 1)];
            const at = labelAt || (points.length % 2 === 0 ? {x: (middle.x + before.x) / 2, y: (middle.y + before.y) / 2} : middle);
            const width = labelWidth(edge.dataset.label);
            const label = element('g', {class: 'da-label' + (highlighted ? ' da-crossed' : '') + change + extra, 'data-from': edge.dataset.from, 'data-to': edge.dataset.to});
            label.append(element('rect', {x: at.x - width / 2, y: at.y - 10.5, width, height: 21, rx: 6}), element('text', {x: at.x, y: at.y + 4.5}, edge.dataset.label));
            svg.append(label);
            if (through) {
                svg.lastChild.append(element('title', {}, through));
                svg.lastChild.classList.add('da-via');
            }
        }
    };
    const ports = new Map(nodes.map((node) => [node.dataset.diagramNode, portsOf(graph.node(node.dataset.diagramNode))]));
    const lines = graph.edges().map((key) => {
        const placed = graph.edge(key);
        const label = Number.isFinite(placed.x) && Number.isFinite(placed.y) ? {x: placed.x, y: placed.y, width: placed.width} : null;
        const line = {edge: edges[placed.index], points: [...throughTheLabel(placed.points, label)], label};
        ports.get(key.v).take(line.points, 'start');
        ports.get(key.w).take(line.points, 'end');

        return line;
    });
    ports.forEach((port) => port.spread());
    lines.forEach((line) => draw(line.edge, line.points, '', line.label));
    sideEdges.forEach((edge) => {
        const from = graph.node(edge.dataset.from);
        const to = graph.node(edge.dataset.to);
        const forward = to.x >= from.x;
        const start = {x: from.x + (forward ? 1 : -1) * from.width / 2, y: from.y};
        const end = {x: to.x + (forward ? -1 : 1) * to.width / 2, y: to.y};
        const bend = Math.max(40, Math.abs(end.x - start.x) / 3) * (forward ? 1 : -1);
        draw(edge, [start, {x: start.x + bend, y: start.y}, {x: end.x - bend, y: end.y}, end], ' da-hub');
    });
    stage.prepend(svg);

    return size;
};

const firstNodeOf = (stage) => {
    let first = null;
    stage.querySelectorAll('[data-diagram-node]:not([hidden])').forEach((node) => {
        node.removeAttribute('data-first-node');
        if (first === null || node.offsetLeft < first.offsetLeft || (node.offsetLeft === first.offsetLeft && node.offsetTop < first.offsetTop)) {
            first = node;
        }
    });
    first?.setAttribute('data-first-node', '');

    return first;
};

const keptView = () => {
    try {
        const kept = JSON.parse(sessionStorage.getItem('pulse-graph-view'));
        sessionStorage.removeItem('pulse-graph-view');

        return kept && Date.now() - kept.savedAt < 20000 ? kept : null;
    } catch (error) {
        return null;
    }
};

const zoomable = (diagram, firstSize) => {
    const view = diagram.querySelector('[data-diagram-view]');
    const stage = diagram.querySelector('[data-diagram-stage]');
    let size = firstSize;
    let scale = 1;
    let x = 0;
    let y = 0;
    const keepServiceNamesInView = () => stage.querySelectorAll('.dg-frame').forEach((frame) => {
        const name = frame.firstElementChild;
        const hidden = {left: -x / scale - frame.offsetLeft, top: (UNDER_THE_CONTROLS - y) / scale - frame.offsetTop};
        const across = Math.max(0, Math.min(hidden.left, frame.offsetWidth - name.offsetWidth - 28));
        const down = hidden.top > 0 ? Math.min(hidden.top + 10, frame.offsetHeight) : 0;
        name.style.transform = `translate(${across}px,${down}px)`;
    });
    let moved = () => {};
    const apply = () => {
        stage.style.transform = `translate(${x}px,${y}px) scale(${scale})`;
        keepServiceNamesInView();
        moved();
    };
    const zoom = (factor, cx = view.clientWidth / 2, cy = view.clientHeight / 2) => {
        const next = Math.min(2.5, Math.max(0.15, scale * factor));
        x = cx - (cx - x) * (next / scale);
        y = cy - (cy - y) * (next / scale);
        scale = next;
        apply();
    };
    const centreOn = (node) => {
        x = view.clientWidth / 2 - (node.offsetLeft + node.offsetWidth / 2) * scale;
        y = view.clientHeight / 2 - (node.offsetTop + node.offsetHeight / 2) * scale;
    };
    const rectAround = (nodes) => {
        const left = Math.min(...nodes.map((node) => node.offsetLeft));
        const top = Math.min(...nodes.map((node) => node.offsetTop));

        return {left, top, width: Math.max(...nodes.map((node) => node.offsetLeft + node.offsetWidth)) - left, height: Math.max(...nodes.map((node) => node.offsetTop + node.offsetHeight)) - top};
    };
    const besides = (nodes) => {
        const ids = new Set(nodes.map((node) => node.dataset.diagramNode));
        const beside = new Set([...diagram.querySelectorAll('[data-diagram-edge]')].flatMap((edge) => ids.has(edge.dataset.from) ? [edge.dataset.to] : (ids.has(edge.dataset.to) ? [edge.dataset.from] : [])));

        return [...stage.querySelectorAll('[data-diagram-node]:not([hidden])')].filter((node) => beside.has(node.dataset.diagramNode));
    };
    const changedTogetherWith = (first) => {
        const together = new Set([first]);
        together.forEach((node) => besides([node]).filter((beside) => beside.hasAttribute('data-change')).forEach((beside) => together.add(beside)));

        return [...together];
    };
    const withMostNodesInView = (kept, centred) => {
        const nodes = [...stage.querySelectorAll('[data-diagram-node]:not([hidden])')].map((node) => ({left: node.offsetLeft * scale, right: (node.offsetLeft + node.offsetWidth) * scale}));
        const edge = 16;
        const whole = (at) => nodes.filter((node) => node.left + at >= edge && node.right + at <= view.clientWidth - edge).length;
        const middle = followedNodesOf(stage).map((node) => (node.offsetLeft + node.offsetWidth / 2) * scale)[0];
        const allowed = (at) => kept.left * scale + at >= edge && (kept.left + kept.width) * scale + at <= view.clientWidth - edge && middle + at >= view.clientWidth * 0.35 && middle + at <= view.clientWidth * 0.65;

        return [centred, ...nodes.flatMap((node) => [edge - node.left, view.clientWidth - edge - node.right])].filter(allowed).reduce((best, at) => whole(at) > whole(best) ? at : best, centred);
    };
    const mostEnlarged = diagram.dataset.diagramFill === 'window' ? MAX_START_SCALE_ALONE : MAX_START_SCALE;
    const reset = (next) => {
        size = next;
        const followed = followedNodesOf(stage);
        const firstChange = followed.length === 0 ? stage.querySelector('[data-diagram-node][data-change]:not([hidden])') : null;
        const near = followed.length > 0 ? rectAround([...followed, ...besides(followed)]) : (firstChange === null ? null : rectAround(changedTogetherWith(firstChange)));
        const fill = diagram.dataset.diagramFill;
        const rest = Math.max(320, Math.round(window.innerHeight - (view.getBoundingClientRect().top + window.scrollY) - 16));
        const compact = diagram.classList.contains('diagram-compact');
        const wholeHeight = compact && fill === 'rest' ? (rest - UNDER_THE_CONTROLS - 8) / size.height : Infinity;
        const whole = Math.min(mostEnlarged, view.clientWidth / size.width, wholeHeight >= MIN_READABLE_SCALE_OF_A_COMPACT_PATH ? wholeHeight : Infinity);
        scale = whole >= (compact ? MIN_READABLE_SCALE_OF_A_COMPACT_PATH : (stage.querySelector('[data-kind="service"]') === null ? MIN_READABLE_SCALE : MIN_READABLE_SCALE_OF_SERVICES)) ? whole : (near === null ? START_SCALE : Math.min(START_SCALE, Math.max(MIN_READABLE_SCALE, (view.clientWidth - 24) / near.width)));
        view.style.height = (fill === 'window' ? window.innerHeight : Math.min(Math.ceil(size.height * scale) + 8 + UNDER_THE_CONTROLS, fill === 'rest' ? rest : Math.round(window.innerHeight * 0.72))) + 'px';
        x = scale * size.width < view.clientWidth ? (view.clientWidth - scale * size.width) / 2 : 0;
        y = UNDER_THE_CONTROLS + (fill === 'window' ? Math.max(0, (view.clientHeight - UNDER_THE_CONTROLS - scale * size.height) / 2) : 0);
        const anchor = stage.querySelector('[data-focused]:not([hidden])') || stage.querySelector('[aria-current]:not([hidden])') || stage.querySelector('[data-failed-message]:not([hidden])') || stage.querySelector('[data-trace-state="traceFailed"]:not([hidden])') || stage.querySelector('[data-step="1"]:not([hidden])') || stage.querySelector('[data-change]:not([hidden])') || firstNodeOf(stage);
        if (anchor && (scale * size.width > view.clientWidth || scale * size.height > view.clientHeight)) {
            if (near !== null) {
                const shown = near.width * scale <= view.clientWidth ? near : rectAround(followed.length > 0 ? followed : [firstChange]);
                x = followed.length === 0 && shown !== near ? 24 - shown.left * scale : view.clientWidth / 2 - (shown.left + shown.width / 2) * scale;
                if (followed.length > 0 && shown === near) {
                    x = withMostNodesInView(near, x);
                }
                y = (view.clientHeight + UNDER_THE_CONTROLS) / 2 - (shown.height * scale <= view.clientHeight - UNDER_THE_CONTROLS ? shown.top + shown.height / 2 : rectAround([anchor]).top + anchor.offsetHeight / 2) * scale;
            } else {
                centreOn(anchor);
                if (anchor.hasAttribute('data-first-node')) {
                    x = view.clientWidth / 4 - (anchor.offsetLeft + anchor.offsetWidth / 2) * scale;
                }
            }
            x = scale * size.width > view.clientWidth ? Math.min(0, Math.max(view.clientWidth - scale * size.width, x)) : (view.clientWidth - scale * size.width) / 2;
            y = Math.min(UNDER_THE_CONTROLS, Math.max(view.clientHeight - scale * size.height, y));
        }
        apply();
    };
    reset(size);
    const drawn = () => { const asked = new URLSearchParams(window.location.search); ['channels', 'queries'].forEach((layer) => asked.delete(layer)); return window.location.pathname + '?' + asked.toString(); };
    const kept = keptView();
    if (kept && kept.drawn === drawn() && Number.isFinite(kept.scale)) {
        scale = kept.scale;
        x = kept.x;
        y = kept.y;
        apply();
    }
    window.addEventListener('pagehide', () => { try { sessionStorage.setItem('pulse-graph-view', JSON.stringify({drawn: drawn(), scale, x, y, savedAt: Date.now()})); } catch (error) {} });

    const toolbar = document.createElement('div');
    toolbar.className = 'graph-tools';
    [['+', 'Zoom in', () => zoom(1.25)], ['−', 'Zoom out', () => zoom(0.8)], ['Fit', 'Fit the whole graph', () => { scale = Math.min(mostEnlarged, view.clientWidth / size.width, (view.clientHeight - UNDER_THE_CONTROLS) / size.height); x = (view.clientWidth - scale * size.width) / 2; y = UNDER_THE_CONTROLS + Math.max(0, (view.clientHeight - UNDER_THE_CONTROLS - scale * size.height) / 2); apply(); }], ['1:1', 'Actual size', () => { zoom(1 / scale); }]].forEach(([text, label, action]) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = text;
        button.setAttribute('aria-label', label);
        button.addEventListener('click', action);
        toolbar.append(button);
    });
    const traced = stage.querySelectorAll('[data-trace-state]').length;
    const all = stage.querySelectorAll('[data-diagram-node]').length;
    if (traced > 0 && traced < all) {
        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.dataset.onlyTrace = '';
        const show = (only) => {
            toggle.setAttribute('aria-pressed', only ? 'true' : 'false');
            toggle.textContent = only ? `Show all ${all} nodes` : `Show only the ${traced} nodes the trace passed`;
            const next = layout(diagram, only);
            if (next) { reset(next); }
        };
        toggle.addEventListener('click', () => show(toggle.getAttribute('aria-pressed') !== 'true'));
        toolbar.append(toggle);
        show(all > ONLY_TRACE_ABOVE_NODES);
    }
    const frame = diagram.querySelector('[data-diagram-frame]');
    frame.append(toolbar);
    const cropped = document.createElement('p');
    cropped.className = 'muted graph-cropped';
    cropped.dataset.graphCropped = '';
    cropped.textContent = 'Part of the graph is outside the view: drag it to move around, or press Fit to see all of it at once.';
    frame.append(cropped);
    const outside = followedNodesOf(stage).length === 0 || window.matchMedia('(max-width: 40rem)').matches ? [] : [['left', -1], ['right', 1]].map(([side, direction]) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'graph-outside graph-outside-' + side;
        button.dataset.graphOutside = side;
        button.addEventListener('click', () => {
            x = Math.min(0, Math.max(view.clientWidth - scale * size.width, x - direction * view.clientWidth * 0.6));
            apply();
        });
        frame.append(button);

        return {button, side};
    });
    const nodesOutside = (side) => [...stage.querySelectorAll('[data-diagram-node]:not([hidden])')].filter((node) => {
        const centre = x + (node.offsetLeft + node.offsetWidth / 2) * scale;

        return side === 'left' ? centre < 0 : centre > view.clientWidth;
    }).length;
    const map = outside.length === 0 ? null : document.createElement('div');
    let mapped = null;
    const partOf = (length, whole) => (100 * length / whole) + '%';
    const mapPart = (className, rect) => {
        const part = document.createElement('i');
        part.className = className;
        part.style.cssText = `left:${partOf(rect.left, size.width)};top:${partOf(rect.top, size.height)};width:${partOf(rect.width, size.width)};height:${partOf(rect.height, size.height)}`;

        return part;
    };
    if (map !== null) {
        map.className = 'graph-map';
        map.dataset.graphMap = '';
        map.innerHTML = '<button type="button" aria-expanded="false" data-graph-map-toggle>Show a map of the path</button><div role="img" hidden></div>';
        map.firstElementChild.addEventListener('click', () => {
            const area = map.lastElementChild;
            area.hidden = !area.hidden;
            map.firstElementChild.setAttribute('aria-expanded', area.hidden ? 'false' : 'true');
            map.firstElementChild.textContent = area.hidden ? 'Show a map of the path' : 'Hide the map';
        });
        map.lastElementChild.addEventListener('click', (event) => {
            const area = map.lastElementChild.getBoundingClientRect();
            x = view.clientWidth / 2 - (event.clientX - area.left) / area.width * size.width * scale;
            y = view.clientHeight / 2 - (event.clientY - area.top) / area.height * size.height * scale;
            apply();
        });
        frame.append(map);
    }
    const showMap = (isCropped) => {
        map.hidden = !isCropped;
        if (!isCropped) { return; }
        const area = map.lastElementChild;
        if (mapped !== size) {
            mapped = size;
            const nodes = [...stage.querySelectorAll('[data-diagram-node]:not([hidden])')];
            area.style.aspectRatio = `${size.width} / ${size.height}`;
            area.replaceChildren(
                ...[...stage.querySelectorAll('.dg-frame')].map((group) => mapPart('graph-map-service', {left: group.offsetLeft, top: group.offsetTop, width: group.offsetWidth, height: group.offsetHeight})),
                ...nodes.map((node) => mapPart(node.hasAttribute('data-focused') ? 'graph-map-node graph-map-followed' : 'graph-map-node', rectAround([node]))),
                mapPart('graph-map-view', {left: 0, top: 0, width: 0, height: 0}),
            );
            area.setAttribute('aria-label', 'Map of the whole path. The frame is the part in view.');
            area.title = 'The frame is the part in view: press a place on this map to move the graph there';
        }
        const left = Math.max(0, -x / scale);
        const top = Math.max(0, -y / scale);
        area.lastElementChild.style.cssText = `left:${partOf(left, size.width)};top:${partOf(top, size.height)};width:${partOf(Math.min(size.width, (view.clientWidth - x) / scale) - left, size.width)};height:${partOf(Math.min(size.height, (view.clientHeight - y) / scale) - top, size.height)}`;
    };
    const showCropped = () => {
        outside.forEach(({button, side}) => {
            const count = nodesOutside(side);
            button.hidden = count === 0;
            button.textContent = side === 'left' ? `← ${count} off-screen` : `${count} off-screen →`;
            button.title = `${count} ${count === 1 ? 'node' : 'nodes'} of this path ${count === 1 ? 'is' : 'are'} ${side} of the view: press to move the view there`;
            button.setAttribute('aria-label', button.title);
        });
        const isCropped = scale * size.width > view.clientWidth + 1 || scale * size.height > view.clientHeight + 1;
        cropped.hidden = map !== null || !isCropped;
        if (map !== null) { showMap(isCropped); }
    };
    showCropped();
    moved = showCropped;

    view.tabIndex = 0;
    view.setAttribute('role', 'group');
    view.setAttribute('aria-label', `${view.getAttribute('aria-label')}, arrow keys pan, plus and minus zoom`);
    view.addEventListener('wheel', (event) => {
        if (!event.ctrlKey && !event.metaKey && document.activeElement !== view) { return; }
        event.preventDefault();
        const bounds = view.getBoundingClientRect();
        zoom(event.deltaY < 0 ? 1.15 : 0.87, event.clientX - bounds.left, event.clientY - bounds.top);
    }, {passive: false});
    let drag = null;
    let dragged = false;
    view.addEventListener('pointerdown', (event) => { drag = {x: event.clientX, y: event.clientY, moved: false}; dragged = false; });
    view.addEventListener('pointermove', (event) => {
        if (!drag) { return; }
        if (Math.abs(event.clientX - drag.x) + Math.abs(event.clientY - drag.y) > 3) { drag.moved = true; view.setPointerCapture(event.pointerId); }
        if (drag.moved) { x += event.clientX - drag.x; y += event.clientY - drag.y; drag.x = event.clientX; drag.y = event.clientY; apply(); }
    });
    view.addEventListener('pointerup', () => { dragged = drag?.moved === true; drag = null; });
    view.addEventListener('pointercancel', () => { drag = null; dragged = false; });
    view.addEventListener('dragstart', (event) => event.preventDefault());
    diagram.addEventListener('pulse:show-step', (event) => {
        const node = stage.querySelector(`[data-diagram-node][data-step="${Number(event.detail)}"]:not([hidden])`);
        if (!node) { return; }
        centreOn(node);
        apply();
        node.classList.add('dn-pointed');
        setTimeout(() => node.classList.remove('dn-pointed'), 2500);
        view.scrollIntoView({block: 'nearest'});
    });
    diagram.addEventListener('pulse:show-node', (event) => {
        const node = stage.querySelector(`[data-diagram-node="${CSS.escape(String(event.detail))}"]:not([hidden])`);
        if (!node) { return; }
        centreOn(node);
        apply();
        node.classList.add('dn-pointed');
        setTimeout(() => node.classList.remove('dn-pointed'), 2500);
        view.scrollIntoView({block: 'nearest'});
    });
    view.addEventListener('click', (event) => {
        if (dragged) {
            event.preventDefault();
            event.stopPropagation();
        }
        dragged = false;
    }, true);
    view.addEventListener('keydown', (event) => {
        if (event.target !== view) { return; }
        const keys = {ArrowLeft: [60, 0], ArrowRight: [-60, 0], ArrowUp: [0, 60], ArrowDown: [0, -60]};
        if (keys[event.key]) { event.preventDefault(); x += keys[event.key][0]; y += keys[event.key][1]; apply(); }
        if (event.key === '+' || event.key === '=') { zoom(1.25); }
        if (event.key === '-') { zoom(0.8); }
    });
    view.addEventListener('focusin', (event) => {
        const node = event.target.closest('[data-diagram-node]');
        if (!node) { return; }
        const left = node.offsetLeft * scale + x;
        const top = node.offsetTop * scale + y;
        if (left < 0 || top < 0 || left + node.offsetWidth * scale > view.clientWidth || top + node.offsetHeight * scale > view.clientHeight) {
            centreOn(node);
            apply();
        }
        view.scrollLeft = 0;
        view.scrollTop = 0;
    });
};

document.querySelectorAll('[data-diagram]').forEach((diagram) => {
    const draw = () => {
        let size = layout(diagram);
        if (size && diagram.hasAttribute('data-diagram-compact') && diagram.querySelector('[data-diagram-view]').clientWidth < size.width * MIN_READABLE_SCALE) {
            compacted(diagram);
            size = layout(diagram);
        }
        if (size) zoomable(diagram, size);
    };
    const full = diagram.closest('.full-graph');
    if (full && !full.open) {
        full.addEventListener('toggle', draw, {once: true});
    } else {
        draw();
    }
});

document.querySelectorAll('[data-diagram]').forEach((diagram) => {
    const light = (node, on) => diagram.querySelectorAll(`.da-hub[data-from="${node.dataset.diagramNode}"],.da-hub[data-to="${node.dataset.diagramNode}"]`).forEach((arrow) => arrow.classList.toggle('da-lit', on));
    diagram.querySelectorAll('[data-diagram-node]').forEach((node) => {
        node.addEventListener('mouseenter', () => light(node, true));
        node.addEventListener('mouseleave', () => light(node, false));
        node.addEventListener('focus', () => light(node, true));
        node.addEventListener('blur', () => light(node, false));
    });
});

document.querySelectorAll('a[href^="#"]').forEach((link) => link.addEventListener('click', () => {
    const closed = document.getElementById(link.hash.slice(1))?.closest('details');
    if (closed) { closed.open = true; }
}));

document.querySelectorAll('[data-trace-step-button]').forEach((button) => {
    button.addEventListener('click', () => document.querySelectorAll('[data-diagram]').forEach((diagram) => diagram.dispatchEvent(new CustomEvent('pulse:show-step', {detail: button.closest('[data-trace-step]').dataset.traceStep}))));
});
document.querySelectorAll('[data-trace-step]').forEach((row) => {
    const mark = (on) => document.querySelectorAll(`[data-diagram-node][data-step="${row.dataset.traceStep}"]`).forEach((node) => node.classList.toggle('dn-pointed', on));
    row.addEventListener('mouseenter', () => mark(true));
    row.addEventListener('mouseleave', () => mark(false));
    row.addEventListener('focusin', () => mark(true));
    row.addEventListener('focusout', () => mark(false));
});
document.querySelectorAll('[data-compare-show]').forEach((button) => {
    button.addEventListener('click', () => document.querySelectorAll('[data-diagram]').forEach((diagram) => diagram.dispatchEvent(new CustomEvent('pulse:show-node', {detail: button.dataset.compareShow}))));
});
