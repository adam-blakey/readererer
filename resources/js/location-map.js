const TILE = 256;
const MAX_ZOOM = 19;

export function project(latitude, longitude, zoom) {
    const size = TILE * 2 ** zoom;
    return [(longitude + 180) / 360 * size, (1 - Math.asinh(Math.tan(latitude * Math.PI / 180)) / Math.PI) / 2 * size];
}

export function unproject(x, y, zoom) {
    const size = TILE * 2 ** zoom;
    return [Math.atan(Math.sinh(Math.PI * (1 - 2 * y / size))) * 180 / Math.PI, x / size * 360 - 180];
}

function setUp(map) {
    const tiles = map.querySelector('[data-location-map-tiles]');
    const inputs = [document.getElementById('field-latitude'), document.getElementById('field-longitude')];
    let zoom = Number(map.dataset.zoom);
    let [x, y] = project(Number(map.dataset.latitude), Number(map.dataset.longitude), zoom);
    let shown = new Map();
    let drag = null;

    const draw = () => {
        const size = TILE * 2 ** zoom;
        x = Math.min(Math.max(x, 0), size);
        y = Math.min(Math.max(y, 0), size);

        const { width, height } = map.getBoundingClientRect();
        const next = new Map();
        for (let row = Math.max(0, Math.floor((y - height / 2) / TILE)); row <= Math.min(2 ** zoom - 1, Math.floor((y + height / 2) / TILE)); row++) {
            for (let column = Math.max(0, Math.floor((x - width / 2) / TILE)); column <= Math.min(2 ** zoom - 1, Math.floor((x + width / 2) / TILE)); column++) {
                const key = `${zoom}/${column}/${row}`;
                const image = shown.get(key) ?? Object.assign(new Image(TILE, TILE), {
                    alt: '',
                    className: 'position-absolute',
                    draggable: false,
                    src: map.dataset.tileUrl.replace('{z}', zoom).replace('{x}', column).replace('{y}', row),
                });
                image.style.left = `${Math.round(column * TILE - x + width / 2)}px`;
                image.style.top = `${Math.round(row * TILE - y + height / 2)}px`;
                next.set(key, image);
            }
        }
        tiles.replaceChildren(...next.values());
        shown = next;
    };

    const save = () => {
        const [latitude, longitude] = unproject(x, y, zoom);
        [latitude, longitude].forEach((value, index) => {
            inputs[index].value = value.toFixed(7);
            inputs[index].dispatchEvent(new Event('input', { bubbles: true }));
        });
    };

    map.addEventListener('pointerdown', (event) => {
        if (event.button !== 0 || event.target.closest('a, button')) {
            return;
        }
        map.setPointerCapture(event.pointerId);
        drag = { x: event.clientX, y: event.clientY };
        map.style.cursor = 'grabbing';
    });

    map.addEventListener('pointermove', (event) => {
        if (!drag) {
            return;
        }
        x -= event.clientX - drag.x;
        y -= event.clientY - drag.y;
        drag = { x: event.clientX, y: event.clientY };
        draw();
        save();
    });

    const stop = () => {
        drag = null;
        map.style.cursor = 'grab';
    };
    map.addEventListener('pointerup', stop);
    map.addEventListener('pointercancel', stop);

    map.querySelectorAll('[data-location-map-zoom]').forEach((button) => button.addEventListener('click', () => {
        const centre = unproject(x, y, zoom);
        zoom = Math.min(Math.max(zoom + Number(button.dataset.locationMapZoom), 0), MAX_ZOOM);
        [x, y] = project(...centre, zoom);
        draw();
    }));

    inputs.forEach((input) => input?.addEventListener('change', () => {
        const [latitude, longitude] = inputs.map((field) => parseFloat(field.value));
        if (Number.isFinite(latitude) && Number.isFinite(longitude)) {
            [x, y] = project(latitude, longitude, zoom);
            draw();
        }
    }));

    new ResizeObserver(draw).observe(map);
}

document.querySelectorAll('[data-location-map]').forEach(setUp);
