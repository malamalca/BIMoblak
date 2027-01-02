import {difference} from './difference.mjs';

self.onmessage = ({data}) => {
    const result = difference(data);
    self.postMessage(result, [result.pixels.buffer]);
};
