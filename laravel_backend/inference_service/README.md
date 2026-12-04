# Gaze inference service

This service runs MediaPipe Face Mesh and the exam YOLO eye model. Laravel exposes
the authenticated callable `test_model_api_mediapipe_and_yolo` and proxies to
this service; the service itself must not be exposed publicly.

The client switch is `window.api_true` at the top of
`../../larabel flutter/flutter_student_laravel_client/assets/gaze-inference-api.js`. It is shared by
calibration and exam tracking. Changing between `"api"` and `"local"` mode
requires a calibration in that mode; the client rejects mismatched saved
calibrations.

Local mode remains available, so the Flutter asset manifest still includes the
YOLO files. As long as those model files are packaged in the client, enabling
the API does not prevent someone from extracting the bundled local weights.
Exclude the model files from a production client build if protecting the YOLO
weights is a requirement; that production build then cannot switch back to
local inference.

## Run locally with Docker

1. Copy the `GAZE_INFERENCE_API_KEY` value from the Laravel `.env` into
   `INFERENCE_API_KEY` below. Use a long random value and keep it private.
2. From `laravel_backend`, build and run the inference container:

   ```powershell
   docker build -t gaze-inference .\inference_service
   docker run --rm -p 8001:8001 `
     -e INFERENCE_API_KEY="your-same-random-value" `
     gaze-inference
   ```

3. Configure the Laravel `.env`:

   ```dotenv
   GAZE_INFERENCE_URL=http://127.0.0.1:8001
   GAZE_INFERENCE_API_KEY=your-same-random-value
   GAZE_INFERENCE_TIMEOUT=15
   ```

The `models` directory must contain the matching `best_w8a32_640.tflite` file.
The client also needs to load `model_1024/eye_keypoint_names.json`; keep that
metadata in sync with the server model.

The service accepts frame images and small grayscale eye crops in memory only.
It does not write camera images or inference inputs to disk. Use HTTPS between
Laravel and the inference service in production, and configure the service key
on the server only.
