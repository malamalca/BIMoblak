import init from 'manifold-3d';
import {intersections} from './intersections.mjs';

self.onmessage = async ({data}) => {
    try {
        const kernel = await init();
        kernel.setup();
        const result = intersections(kernel, data, progress => self.postMessage({progress}));
        const buffers = result.hits.flatMap(({surface}) => surface
            ? [surface.positions.buffer, surface.indices.buffer] : []);
        self.postMessage({result}, buffers);
    } catch (error) {
        console.error(error);
        self.postMessage({error: true});
    }
};
