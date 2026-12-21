// Mapa do salão (M-PDV-1): editor com arrastar mesas e visão do PDV que encolhe para caber na tela.
const GRID = 8;
const MAX = 2000;
const snap = (v) => Math.max(0, Math.min(MAX, Math.round(v / GRID) * GRID));

const registerFloorMap = () => {
    // Visão somente leitura: escala o mapa para a largura disponível (celular não rola de lado).
    Alpine.data('floorMapView', (width, height) => ({
        scale: 1,
        init() {
            this.fit();
            this._ro = new ResizeObserver(() => this.fit());
            this._ro.observe(this.$el);
        },
        destroy() {
            this._ro?.disconnect();
        },
        fit() {
            const available = this.$el.clientWidth;
            this.scale = available > 0 ? Math.min(1, available / width) : 1;
        },
        get boxStyle() {
            return `height:${Math.ceil(height * this.scale)}px`;
        },
        get innerStyle() {
            return `width:${width}px;height:${height}px;transform:scale(${this.scale});transform-origin:top left`;
        },
    }));

    // Editor: arrasta com mouse/toque, setas movem 8 px (Shift = 40 px), grava tudo de uma vez.
    Alpine.data('floorMapEditor', (config) => ({
        items: config.items,
        width: config.width,
        height: config.height,
        selectedId: null,
        dirty: config.items.some((i) => i.auto),
        scale: 1,
        drag: null,
        saving: false,

        init() {
            this._ro = new ResizeObserver(() => this.fit());
            this._ro.observe(this.$refs.frame);
            this.fit();
        },
        destroy() {
            this._ro?.disconnect();
        },
        fit() {
            const available = this.$refs.frame.clientWidth;
            this.scale = available > 0 ? Math.min(1, available / this.canvasWidth) : 1;
        },
        get canvasWidth() {
            return Math.max(this.width, ...this.items.map((i) => i.x + i.w + 16), 320);
        },
        get canvasHeight() {
            return Math.max(this.height, ...this.items.map((i) => i.y + i.h + 16), 240);
        },
        get selected() {
            return this.items.find((i) => i.id === this.selectedId) || null;
        },
        shapeSize(shape) {
            return shape === 'round' ? [104, 104] : shape === 'rect' ? [168, 88] : [104, 88];
        },
        setShape(shape) {
            const item = this.selected;
            if (!item) return;
            item.shape = shape;
            [item.w, item.h] = this.shapeSize(shape);
            this.dirty = true;
        },
        style(item) {
            const active = item.id === this.selectedId;
            return `left:${item.x}px;top:${item.y}px;width:${item.w}px;height:${item.h}px;${active ? 'z-index:2;' : ''}`;
        },
        select(item) {
            this.selectedId = item.id;
        },
        start(event, item) {
            this.select(item);
            this.drag = { id: item.id, px: event.clientX, py: event.clientY, x: item.x, y: item.y };
            event.currentTarget.setPointerCapture?.(event.pointerId);
        },
        move(event) {
            if (!this.drag) return;
            const item = this.items.find((i) => i.id === this.drag.id);
            if (!item) return;
            item.x = snap(this.drag.x + (event.clientX - this.drag.px) / this.scale);
            item.y = snap(this.drag.y + (event.clientY - this.drag.py) / this.scale);
            this.dirty = true;
        },
        end() {
            this.drag = null;
        },
        nudge(event, item) {
            const step = event.shiftKey ? 40 : GRID;
            const delta = { ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step] }[event.key];
            if (!delta) return;
            event.preventDefault();
            item.x = snap(item.x + delta[0]);
            item.y = snap(item.y + delta[1]);
            this.dirty = true;
        },
        clampField(item, field) {
            item[field] = snap(Number(item[field]) || 0);
            this.dirty = true;
        },
        async save() {
            this.saving = true;
            try {
                await this.$wire.saveMapLayout(this.items.map((i) => ({ id: i.id, pos_x: i.x, pos_y: i.y, shape: i.shape, zone: i.zone, capacity: Number(i.capacity) || 1 })));
                this.items.forEach((i) => { i.auto = false; });
                this.dirty = false;
            } finally {
                this.saving = false;
            }
        },
    }));
};

if (window.Alpine) {
    registerFloorMap();
} else {
    document.addEventListener('alpine:init', registerFloorMap, { once: true });
}
