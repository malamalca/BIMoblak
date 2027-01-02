function raster(width, height) {
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    return canvas;
}

async function drawPage(page, frame, matrix, signal) {
    const {width, height, scale, x, y} = frame;
    const canvas = raster(width, height);
    const [a, b, c, d, e, f] = matrix;
    const task = page.render({
        canvasContext: canvas.getContext('2d', {willReadFrequently: true}),
        viewport: page.getViewport({scale}),
        transform: [a, b, c, d, (e - x) * scale, (f - y) * scale],
        background: 'white',
    });
    const cancel = () => task.cancel();
    signal.addEventListener('abort', cancel, {once: true});
    try {
        await task.promise;
    } finally {
        signal.removeEventListener('abort', cancel);
    }
    return canvas;
}

function analyse(frame, area, signal) {
    const {old, current, width, height, x, y, scale, overview} = frame;
    const pixels = canvas => canvas.getContext('2d').getImageData(0, 0, width, height).data;
    const before = pixels(old), after = pixels(current);
    const clip = area && {x: (area.x - x) * scale, y: (area.y - y) * scale, w: area.w * scale, h: area.h * scale};
    const worker = new Worker(new URL('./worker.mjs', import.meta.url), {type: 'module'});
    let cancel;
    return new Promise((resolve, reject) => {
        cancel = () => reject(signal.reason);
        signal.addEventListener('abort', cancel, {once: true});
        worker.onerror = reject;
        worker.onmessage = ({data}) => resolve(data);
        worker.postMessage({before, after, width, height, scale, overview, area: clip}, [before.buffer, after.buffer]);
    }).finally(() => {
        signal.removeEventListener('abort', cancel);
        worker.terminate();
    });
}

// One bounded overview determines the regions. Zooming renders just the visible PDF crop.
export async function renderPair(pages, rect, target, matrix, area, signal) {
    const overview = !target;
    const scale = Math.min(target || Infinity, 2800 / Math.max(rect.w, rect.h), Math.sqrt(4200000 / (rect.w * rect.h)));
    const width = Math.ceil(rect.w * scale), height = Math.ceil(rect.h * scale);
    const frame = {...rect, width, height, scale, overview};
    const identity = [1, 0, 0, 1, 0, 0];
    [frame.old, frame.current] = await Promise.all([
        drawPage(pages[0], frame, matrix || identity, signal),
        drawPage(pages[1], frame, identity, signal),
    ]);
    signal.throwIfAborted();
    const {pixels, boxes} = await analyse(frame, area, signal);
    frame.diff = raster(width, height);
    frame.diff.getContext('2d').putImageData(new ImageData(pixels, width, height), 0, 0);
    frame.boxes = boxes;
    return frame;
}
