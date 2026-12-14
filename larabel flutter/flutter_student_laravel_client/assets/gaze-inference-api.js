// Shared by the calibration and exam pages. Set false to use the local models.
window.api_true = false;

window.GazeInferenceApi = (() => {
  const functionPath = "/api/functions/test_model_api_mediapipe_and_yolo";
  const sessionWaiters = [];

  function hasSession(session) {
    return (
      session &&
      typeof session.accessToken === "string" &&
      session.accessToken.length > 0 &&
      typeof session.apiBaseUrl === "string" &&
      session.apiBaseUrl.length > 0
    );
  }

  function setSession(session) {
    if (!hasSession(session)) return;
    window.__laravelSession = session;
    for (const resolve of sessionWaiters.splice(0)) resolve(session);
  }

  function waitForSession() {
    if (hasSession(window.__laravelSession)) {
      return Promise.resolve(window.__laravelSession);
    }
    return new Promise((resolve, reject) => {
      const timer = setTimeout(() => {
        const index = sessionWaiters.indexOf(onSession);
        if (index >= 0) sessionWaiters.splice(index, 1);
        reject(new Error("Your authenticated Laravel session is unavailable."));
      }, 10000);
      function onSession(session) {
        clearTimeout(timer);
        resolve(session);
      }
      sessionWaiters.push(onSession);
    });
  }

  if (hasSession(window.__laravelSession)) setSession(window.__laravelSession);

  function encodeImage(image, maxDimension = 640) {
    const width = image.videoWidth || image.width;
    const height = image.videoHeight || image.height;
    if (!width || !height) throw new Error("The camera image is not ready.");

    const scale = Math.min(1, maxDimension / Math.max(width, height));
    const canvas = document.createElement("canvas");
    canvas.width = Math.max(1, Math.round(width * scale));
    canvas.height = Math.max(1, Math.round(height * scale));
    const context = canvas.getContext("2d");
    if (!context) throw new Error("Could not prepare the camera image.");
    context.drawImage(image, 0, 0, canvas.width, canvas.height);
    return canvas.toDataURL("image/jpeg", 0.72).split(",", 2)[1];
  }

  function encodeGrayTensor(tensor, size, nhwc) {
    const pixels = size * size;
    if (tensor.length !== pixels * 3) {
      throw new Error("The eye model input has an unexpected size.");
    }

    const gray = new Uint8Array(pixels);
    for (let i = 0; i < pixels; i++) {
      gray[i] = Math.max(
        0,
        Math.min(255, Math.round(tensor[nhwc ? i * 3 : i] * 255)),
      );
    }

    let binary = "";
    const chunkSize = 0x8000;
    for (let offset = 0; offset < gray.length; offset += chunkSize) {
      binary += String.fromCharCode(
        ...gray.subarray(offset, Math.min(offset + chunkSize, gray.length)),
      );
    }
    return btoa(binary);
  }

  async function invoke(data) {
    const session = await waitForSession();
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 15000);
    let response;
    try {
      response = await fetch(
        `${session.apiBaseUrl.replace(/\/+$/, "")}${functionPath}`,
        {
          method: "POST",
          headers: {
            Accept: "application/json",
            "Content-Type": "application/json",
            Authorization: `Bearer ${session.accessToken}`,
          },
          body: JSON.stringify({ data }),
          signal: controller.signal,
        },
      );
    } catch (error) {
      if (error?.name === "AbortError") {
        throw new Error("Gaze inference request timed out.");
      }
      throw error;
    } finally {
      clearTimeout(timeout);
    }
    const payload = await response.json().catch(() => null);
    if (!response.ok) {
      throw new Error(
        payload?.error ||
          payload?.message ||
          `Gaze inference request failed (${response.status}).`,
      );
    }
    return payload;
  }

  async function getModelInfo() {
    return invoke({ operation: "info" });
  }

  async function detectFace(image) {
    const result = await invoke({
      operation: "face_mesh",
      image: encodeImage(image),
    });
    if (!Array.isArray(result?.multiFaceLandmarks)) {
      throw new Error("The inference API returned invalid face landmarks.");
    }
    return result;
  }

  async function inferYolo(tensor, size, nhwc) {
    const result = await invoke({
      operation: "yolo",
      imageGray: encodeGrayTensor(tensor, size, nhwc),
      size,
    });
    if (
      !Array.isArray(result?.output) ||
      result.output.length === 0 ||
      !result.output.every(Number.isFinite)
    ) {
      throw new Error("The inference API returned invalid YOLO output.");
    }
    return Float32Array.from(result.output);
  }

  window.addEventListener("message", (event) => {
    if (
      event.origin === location.origin &&
      event.source === window.parent &&
      event.data?.action === "setLaravelSession" &&
      event.data.session &&
      typeof event.data.session.accessToken === "string" &&
      typeof event.data.session.apiBaseUrl === "string"
    ) {
      setSession(event.data.session);
    }
  });

  return {
    enabled: () => window.api_true === true,
    getModelInfo,
    detectFace,
    inferYolo,
  };
})();
