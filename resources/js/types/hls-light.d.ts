/** hls.js ships its light build without declarations; its API is the main build's. */
declare module 'hls.js/light' {
    export { default } from 'hls.js';
}
