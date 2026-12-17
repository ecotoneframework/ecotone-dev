const MIN_SPAN = 50;
const HOP = '⇢ ';
const LANES_BEFORE_A_FAILURE = 12;
const LANE_HEIGHT = 26;

const niceStep = (range) => {
    const rough = range / 8;
    const magnitude = 10 ** Math.floor(Math.log10(rough));
    return Math.max(1, Math.round([1, 2, 5, 10].map((multiple) => multiple * magnitude).find((step) => step >= rough)));
};

const format = (micro, range) => {
    const text = (value, digits = 2) => String(+value.toFixed(digits));
    if (range < 1000) return Math.round(micro) + ' µs';
    return range >= 2000000 || micro >= 2000000 ? text(micro / 1000000, range >= 200000 ? 2 : 4) + ' s' : text(micro / 1000) + ' ms';
};

const ready = (fn) => (document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', fn) : fn());

ready(() => {
    const flame = document.querySelector('[data-flame]');
    if (!flame) {
        return;
    }
    const total = Math.max(1, Number(flame.dataset.timelineTotal));
    const plot = flame.querySelector('[data-flame-plot]');
    const lanes = plot.querySelector('.flame-lanes');
    const axis = plot.querySelector('.flame-axis');
    const bars = [...flame.querySelectorAll('[data-flame-span]')];
    const waits = [...flame.querySelectorAll('[data-flame-wait]')];
    const panels = flame.querySelector('[data-flame-panels]');
    const range = flame.querySelector('[data-flame-range]');
    const zoomToSpan = flame.querySelector('[data-zoom="span"]');
    const tip = Object.assign(document.createElement('div'), {className: 'flame-tip', hidden: true});
    tip.setAttribute('role', 'tooltip');
    flame.append(tip);
    let view = [0, total];
    let selected = null;
    let rowOfLane = new Map();
    const rowOf = (element) => rowOfLane.get(Number(element.dataset.lane)) ?? 0;

    bars.forEach((bar) => {
        bar.dataset.tip = bar.title;
        bar.removeAttribute('title');
    });
    waits.forEach((wait) => {
        wait.dataset.tip = wait.title;
        wait.removeAttribute('title');
    });

    const place = (element, minimum) => {
        const start = Number(element.dataset.offset);
        const end = start + Number(element.dataset.duration);
        const span = view[1] - view[0];
        element.hidden = end < view[0] || start > view[1];
        element.style.left = ((start - view[0]) / span * 100) + '%';
        element.style.width = Math.max(minimum, Number(element.dataset.duration) / span * 100) + '%';
    };

    const measure = document.createElement('canvas').getContext('2d');
    const labelWidth = (bar) => {
        const style = getComputedStyle(bar);
        measure.font = style.fontWeight + ' ' + style.fontSize + ' ' + style.fontFamily;
        return measure.measureText((bar.hasAttribute('data-hop') ? HOP : '') + bar.dataset.name).width + 18;
    };

    const placeLabels = () => {
        lanes.querySelectorAll('[data-flame-label]').forEach((label) => label.remove());
        const frame = lanes.getBoundingClientRect();
        const taken = [...bars, ...waits].filter((element) => !element.hidden).map((element) => {
            const box = element.getBoundingClientRect();
            return {lane: element.dataset.lane, from: box.left - frame.left, to: box.right - frame.left, owner: element.dataset.for ?? element.dataset.index};
        });
        bars.filter((bar) => !bar.hidden).forEach((bar) => {
            const own = taken.filter((box) => box.owner === bar.dataset.index);
            const from = Math.min(...own.map((box) => box.from));
            const to = Math.max(...own.map((box) => box.to));
            const needed = labelWidth(bar);
            const others = taken.filter((box) => box.lane === bar.dataset.lane && box.owner !== bar.dataset.index);
            const fits = (left, right) => left >= 0 && right <= frame.width
                && !others.some(box => box.from < right && box.to > left);
            const inside = bar.getBoundingClientRect().width >= needed;
            const side = inside ? null
                : fits(to, to + needed) ? 'after' : fits(from - needed, from) ? 'before' : null;
            bar.toggleAttribute('data-label-beside', side !== null);
            bar.toggleAttribute('data-label-hidden', !inside && side === null);
            if (side === null) {
                return;
            }
            taken.push({lane: bar.dataset.lane, from: side === 'after' ? to : from - needed, to: side === 'after' ? to + needed : from, owner: 'label'});
            const label = Object.assign(document.createElement('span'), {className: 'flame-label', textContent: bar.dataset.name});
            label.dataset.flameLabel = '';
            label.dataset.for = bar.dataset.index;
            label.dataset.lane = bar.dataset.lane;
            label.dataset.side = side;
            label.toggleAttribute('data-hop', bar.hasAttribute('data-hop'));
            label.setAttribute('aria-hidden', 'true');
            label.style.setProperty('--lane', rowOf(bar));
            label.style[side === 'after' ? 'left' : 'right'] = (side === 'after' ? to : frame.width - from) + 'px';
            lanes.append(label);
        });
    };

    const labelLoneWaits = () => {
        const frame = lanes.getBoundingClientRect();
        waits.filter((wait) => !wait.hidden).forEach((wait) => {
            const bar = bars.find((candidate) => candidate.dataset.index === wait.dataset.for);
            const box = wait.getBoundingClientRect();
            const text = bar ? 'queue wait of ' + bar.dataset.name : '';
            measure.font = '400 12px ' + getComputedStyle(lanes).fontFamily;
            if (!bar || !bar.hidden || Math.min(box.right, frame.right) - Math.max(box.left, frame.left) < measure.measureText(text).width + 28) {
                return;
            }
            const label = Object.assign(document.createElement('span'), {className: 'flame-label', textContent: text});
            label.dataset.flameLabel = '';
            label.dataset.waitOf = bar.dataset.index;
            label.setAttribute('aria-hidden', 'true');
            label.style.setProperty('--lane', rowOf(wait));
            label.style.left = (Math.max(0, wait.getBoundingClientRect().left - frame.left) + 8) + 'px';
            lanes.append(label);
        });
    };

    const draw = () => {
        bars.forEach((bar) => place(bar, 0.5));
        waits.forEach((wait) => place(wait, 0));
        const shown = [...bars, ...waits].filter((element) => !element.hidden);
        rowOfLane = new Map([...new Set(shown.map((element) => Number(element.dataset.lane)))].sort((first, second) => first - second).map((lane, row) => [lane, row]));
        shown.forEach((element) => element.style.setProperty('--lane', rowOf(element)));
        lanes.style.height = (Math.max(1, rowOfLane.size) * LANE_HEIGHT + 6) + 'px';
        if (selected) {
            laneMark.style.setProperty('--lane', rowOf(selected));
            laneMark.hidden = selected.hidden;
            if (!selected.hidden) {
                showLane(selected);
            }
        }
        placeLabels();
        labelLoneWaits();
        const span = view[1] - view[0];
        const step = niceStep(span);
        axis.replaceChildren();
        for (let at = Math.ceil(view[0] / step) * step; at <= view[1]; at += step) {
            const tick = Object.assign(document.createElement('span'), {className: 'flame-tick', textContent: format(at, span)});
            tick.dataset.flameTick = '';
            tick.style.left = ((at - view[0]) / span * 100) + '%';
            axis.append(tick);
        }
        range.textContent = 'Showing ' + format(view[0], span) + ' – ' + format(view[1], span) + (span < total ? ' of ' + format(total, total) : '');
    };

    const zoomTo = (from, to) => {
        const start = Math.max(0, Math.min(from, to));
        const end = Math.min(total, Math.max(from, to));
        view = end - start < MIN_SPAN ? view : [start, end];
        draw();
    };

    const picker = flame.querySelector('[data-step-picker]');
    const step = picker.querySelector('select');
    picker.hidden = false;
    step.addEventListener('change', () => {
        if (!step.value) return;
        history.replaceState(null, '', '#' + step.value);
        openFromHash();
        if (selected) {
            zoomToSpan.click();
            selected.scrollIntoView({block: 'center'});
        } else {
            document.getElementById(step.value).scrollIntoView({block: 'center'});
        }
    });

    const layout = flame.querySelector('.flame-layout');
    const laneMark = Object.assign(document.createElement('div'), {className: 'flame-lane-mark', hidden: true});
    lanes.prepend(laneMark);
    const scroll = flame.querySelector('.flame-scroll');
    const showPanels = (shown) => {
        const changed = layout.classList.contains('has-selection') !== shown;
        panels.classList.toggle('has-selection', shown);
        layout.classList.toggle('has-selection', shown);
        if (changed) {
            placeLabels();
            labelLoneWaits();
        }
    };

    const showLane = (bar) => {
        const lanesAbove = Math.floor(scroll.clientHeight / 3 / LANE_HEIGHT);
        scroll.scrollTop = Math.max(0, rowOf(bar) - lanesAbove) * LANE_HEIGHT;
    };

    const select = (bar) => {
        panels.querySelectorAll('.span-panel.open').forEach((panel) => panel.classList.remove('open'));
        bars.forEach((other) => {
            other.classList.toggle('selected', other === bar);
            other.removeAttribute('aria-current');
        });
        selected = bar;
        step.value = bar ? bar.hash.slice(1) : location.hash.slice(1);
        zoomToSpan.disabled = bar === null;
        zoomToSpan.classList.toggle('pri', bar !== null);
        laneMark.hidden = bar === null || bar.hidden;
        laneMark.style.setProperty('--lane', bar ? rowOf(bar) : 0);
        showPanels(bar !== null);
        if (bar !== null) {
            bar.setAttribute('aria-current', 'true');
            const panel = document.getElementById(bar.hash.slice(1));
            panel.classList.add('open');
            panel.dispatchEvent(new CustomEvent('pulse:shown', {bubbles: true}));
            showLane(bar);
        }
    };

    bars.forEach((bar) => bar.addEventListener('click', (event) => {
        event.preventDefault();
        select(bar);
        history.replaceState(null, '', bar.hash);
    }));

    const showTip = (event) => {
        const target = event.target.closest('[data-tip]');
        if (!target) {
            return;
        }
        const box = target.getBoundingClientRect();
        tip.textContent = target.dataset.tip;
        tip.hidden = false;
        let left = Math.max(4, Math.min(box.left, window.innerWidth - tip.offsetWidth - 4));
        let top = box.bottom + 6;
        const selected = document.querySelector('[data-flame-panels] .span-panel.open');
        const panel = selected === null ? null : selected.getBoundingClientRect();
        if (panel !== null && left + tip.offsetWidth > panel.left && left < panel.right && top + tip.offsetHeight > panel.top && top < panel.bottom) {
            left = Math.max(4, panel.left - tip.offsetWidth - 4);
            if (left + tip.offsetWidth > panel.left) {
                top = Math.max(4, box.top - tip.offsetHeight - 6);
            }
        }
        tip.style.left = left + 'px';
        tip.style.top = top + 'px';
    };
    const hideTip = () => { tip.hidden = true; };
    lanes.addEventListener('mouseover', showTip);
    lanes.addEventListener('focusin', showTip);
    lanes.addEventListener('mouseout', hideTip);
    lanes.addEventListener('focusout', hideTip);
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape') { hideTip(); } });

    lanes.addEventListener('keydown', (event) => {
        const current = event.target.closest('[data-flame-span]');
        if (!current || !['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(event.key)) {
            return;
        }
        const lane = Number(current.dataset.lane);
        const offset = Number(current.dataset.offset);
        const visible = bars.filter((bar) => !bar.hidden && bar !== current);
        const pick = (candidates, distance) => candidates.sort((first, second) => distance(first) - distance(second))[0];
        const next = {
            ArrowRight: () => pick(visible.filter((bar) => bar.dataset.lane === current.dataset.lane && Number(bar.dataset.offset) >= offset), (bar) => Number(bar.dataset.offset) - offset),
            ArrowLeft: () => pick(visible.filter((bar) => bar.dataset.lane === current.dataset.lane && Number(bar.dataset.offset) <= offset), (bar) => offset - Number(bar.dataset.offset)),
            ArrowDown: () => pick(visible.filter((bar) => Number(bar.dataset.lane) > lane), (bar) => (Number(bar.dataset.lane) - lane) * total + Math.abs(Number(bar.dataset.offset) - offset)),
            ArrowUp: () => pick(visible.filter((bar) => Number(bar.dataset.lane) < lane), (bar) => (lane - Number(bar.dataset.lane)) * total + Math.abs(Number(bar.dataset.offset) - offset)),
        }[event.key]();
        if (next) {
            event.preventDefault();
            next.focus();
        }
    });

    flame.addEventListener('click', (event) => {
        const action = event.target.closest('[data-zoom]')?.dataset.zoom;
        const middle = (view[0] + view[1]) / 2;
        const half = (view[1] - view[0]) / 2;
        if (action === 'in') {
            zoomTo(middle - half / 2, middle + half / 2);
        } else if (action === 'out') {
            zoomTo(middle - half * 2, middle + half * 2);
        } else if (action === 'reset') {
            view = [0, total];
            draw();
        } else if (action === 'span' && selected) {
            const start = Number(selected.dataset.offset);
            const padding = Math.max(Number(selected.dataset.duration) * 0.1, MIN_SPAN);
            zoomTo(start - padding, start + Number(selected.dataset.duration) + padding);
        }
    });

    let brush = null;
    let origin = null;
    const microAt = (event) => {
        const box = lanes.getBoundingClientRect();
        return view[0] + Math.min(1, Math.max(0, (event.clientX - box.left) / box.width)) * (view[1] - view[0]);
    };
    plot.addEventListener('pointerdown', (event) => {
        if (event.button !== 0 || event.target.closest('[data-flame-span]')) {
            return;
        }
        origin = {micro: microAt(event), x: event.clientX};
        plot.setPointerCapture(event.pointerId);
    });
    plot.addEventListener('pointermove', (event) => {
        if (origin === null) {
            return;
        }
        brush ??= plot.appendChild(Object.assign(document.createElement('div'), {className: 'flame-brush'}));
        const box = plot.getBoundingClientRect();
        const [left, right] = [origin.x, event.clientX].sort((first, second) => first - second);
        brush.style.left = (left - box.left) + 'px';
        brush.style.width = (right - left) + 'px';
    });
    plot.addEventListener('pointerup', (event) => {
        if (origin === null) {
            return;
        }
        const moved = Math.abs(event.clientX - origin.x) > 4;
        brush?.remove();
        brush = null;
        if (moved) {
            zoomTo(origin.micro, microAt(event));
        }
        origin = null;
    });

    const openFromHash = () => {
        const bar = bars.find((candidate) => candidate.hash === location.hash);
        if (bar) {
            select(bar);
            return;
        }
        const panel = /^#span-\d+$/.test(location.hash) ? panels.querySelector(location.hash) : null;
        if (panel) {
            select(null);
            panel.classList.add('open');
            showPanels(true);
            panel.dispatchEvent(new CustomEvent('pulse:shown', {bubbles: true}));
        }
    };
    window.addEventListener('hashchange', () => {
        openFromHash();
        const panel = /^#span-\d+$/.test(location.hash) ? panels.querySelector(location.hash) : null;
        if (panel) {
            panel.scrollIntoView({block: 'nearest'});
        }
    });
    document.querySelectorAll('a[href="#step-list"]').forEach((link) => link.addEventListener('click', () => { document.getElementById('step-list').open = true; }));
    draw();
    openFromHash();
    const opened = location.hash ? null : bars.find((bar) => bar.hash === flame.dataset.openStep);
    if (opened) {
        select(opened);
        zoomToSpan.click();
        showLane(opened);
    }
    if (selected === null && !location.hash) {
        const failing = bars.find((bar) => bar.hash === flame.dataset.failingStep);
        if (failing) {
            select(failing);
            const start = Number(failing.dataset.offset);
            const length = Number(failing.dataset.duration);
            if (length < total / 100) {
                const lane = Number(failing.dataset.lane);
                const before = new Map();
                bars.forEach((bar) => {
                    const distance = lane - Number(bar.dataset.lane);
                    const offset = Number(bar.dataset.offset);
                    if (distance > 0 && distance <= LANES_BEFORE_A_FAILURE && offset <= start) {
                        before.set(distance, Math.max(before.get(distance) ?? 0, offset));
                    }
                });
                const from = Math.min(start, ...before.values());
                const padding = Math.max((start + length - from) * 0.08, MIN_SPAN);
                zoomTo(from - padding, start + length + padding);
                showLane(failing);
            }
        }
    }
    window.addEventListener('resize', () => { placeLabels(); labelLoneWaits(); });
});
