// Runs the detailed face check beside the page instead of in it. On a slow phone one check takes over
// half a second, and the page could not move the line around the face meanwhile.
import { FaceLandmarker, FilesetResolver } from '@mediapipe/tasks-vision';

let model = null;

self.onmessage = async ({ data }) => {
    if (data.start) {
        try {
            const runtime = await FilesetResolver.forVisionTasks(data.start.runtime);
            model = await FaceLandmarker.createFromOptions(runtime, data.start.options);
            // The first use includes slow setup, and shows whether this browser can do it here at all.
            const blank = new OffscreenCanvas(320, 240);
            blank.getContext('2d').fillRect(0, 0, 320, 240);
            model.detect(blank);
            self.postMessage({ ready: true });
        } catch (error) {
            self.postMessage({ ready: false, error: String(error?.message || error) });
        }
        return;
    }
    try {
        const { faceLandmarks, faceBlendshapes, facialTransformationMatrixes } = model.detect(data.image);
        self.postMessage({ id: data.id, result: { faceLandmarks, faceBlendshapes, facialTransformationMatrixes } });
    } catch (error) {
        self.postMessage({ id: data.id, error: String(error?.message || error) });
    } finally {
        data.image.close();
    }
};
