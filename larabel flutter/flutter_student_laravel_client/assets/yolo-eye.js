// yolo-eye.js — YOLO eyelid/iris keypoints (LiteRT .tflite) for the gaze pipeline.
// Load order:  gaze-core.js  -  yolo-eye.js  -  gaze-calibration.js / exam-gaze-block.js
//
// MediaPipe finds the face, eye corners and head pose (GazeCore.extract).
//
// FUSION MODE (cfg.fuse = true, default):
//   * Every camera frame, the iris offset comes from MediaPipe (468 / 473), measured against
//     MediaPipe's own eye corners. Smooth, no waiting for the model.
//   * YOLO runs in the background. Its iris is measured against the SAME MediaPipe corners, so
//     (YOLO - MediaPipe) is pure iris error. That difference is low-passed (cfg.fuseTau) and added
//     to MediaPipe as a slowly-corrected bias. YOLO's own corner / eyelid keypoints are NOT used
//     for the offset any more, so their noise no longer reaches the features.
//
// Calibration and exam MUST use the same mode. Features changed recalibrate
//
//   await YoloEye.init();
//   const raw = await YoloEye.extract(lm, W, H, videoEl);   
//                                                          
//   const smooth = YoloEye.makeSmoother(250);
//   const s = smooth(raw, performance.now());               

const YoloEye = (() => {
  const DEBUG = false; // Enables model logs and keypoint/box overlays only when debugging.
  const cfg = {
    modelUrl: "./model_1024/best_w8a32_640.tflite", // w8a32: balanced speed + accuracy
    jsonUrl: "./model_1024/eye_keypoint_names.json",
    accelerators: ["webgpu", "wasm"], // tried in order; wasm (CPU) is the fallback if WebGPU is missing
    litertBase: "https://cdn.jsdelivr.net/npm/@litertjs/core@2.5.3",
    refine: false, // DISABLED: 2nd pass is slow, skip it
    tta: 1, 
    distanceComp: true, // scale the offset by (SCALE_REF / face scale)
    blinkEar: 0.14, // MediaPipe eye-aspect-ratio below this = eye closed
    disagree: 0.10, // (non-fusion modes) ox difference above this: pick best eye instead of averaging
    minCut: 0.5, // min cutoff on the eye offset (lower = steadier when still)
    beta: 4, // speed coefficient (features are in eye-widths, so this needs to be SMALL; try 1)
    headCompDelay: 300, // ms: legacy default; new calibration settings are saved with the model
    boxSmoothing: 0.85, // smoothing of the crop box position
    gpuRetries: 0, // 0 = go straight to CPU after GPU reset
    inferenceIntervalMs: 100, // YOLO correction rate; MediaPipe still processes every camera frame.

    // The crop is cut from the MediaPipe eye corners. It used to follow them every frame, so the same eye was cut
    // out slightly differently each time and the YOLO keypoints moved with it. Now the box stays put and only
    // moves when the eye really moved. Distances are in eye-widths.
    boxMove: 0.08, // move the box when the eye centre has shifted by more than this
    boxScale: 0.08, // ...or the eye width changed by more than this (fraction)
    boxAngle: 0.06, // ...or the eye line turned by more than this (rad, about 3.4 deg)
    boxRecenter: 0.12, // ...or YOLO's own corners say the eye sits this far off-centre in the box
    boxMissMax: 3, // YOLO found nothing this many frames in a row: drop the box and re-find the eye

    // FUSION
    fuse: true, // MediaPipe iris every frame + slow YOLO bias correction
    ref: "mp", // used when fuse is false: "mp" = MediaPipe corners, "yolo" = YOLO corners/lid centre
    fuseTau: 500, // ms: how fast YOLO corrects MediaPipe's bias (higher = slower, steadier correction)
    fuseGate: 0.12, // eye-widths: YOLO samples further than this from the running bias are rejected
    fuseMinQ: 0.25, // samples below this quality are rejected (score * keypoint confidence * EAR)
    fuseMinEar: 0.16, // skip bias updates when the lid partly covers the iris (both sources unreliable)
    fuseSkipFirst: 3, // ignore initial YOLO results while the GPU and exposure settle
    fuseSeedN: 5, // seed the bias from the median of this many samples
    fuseSeedSpread: 0.05, // maximum seed-sample spread in eye-widths
    fuseWarmMaxMs: 3000, // wait this long for both eyes before allowing one
  };

  const NK = 13, CONF = 0.05, KCONF = 0.30, DISAGREE = 0.10;
  const VARS = [[0.025, -0.02, 1.03], [-0.025, 0.02, 0.97]]; // extra crops: shift (x, y in eye-widths) and zoom
  const IRIS_Y_NO_TB = false; //Use all iris points including top/bottom for better Y-axis accuracy
  const FLIP = { L: false, R: true };
  const EYES = { L: [33, 133, 159, 145], R: [362, 263, 386, 374] }; // [corner a, corner b, lid up, lid low]
  const IRIS = { L: 468, R: 473 }; // MediaPipe iris centres (refineLandmarks: true)
  const SCALE_REF = 0.28; // face-width / frame-width the distance factor is relative to
  const REF_EYE_PX = 50; // eye width (px) at which smoothing is at its base value
  const EYE_PER_RAD = GazeCore.EYE_PER_RAD ?? 0.4;
  const HEAD = ["yaw", "pitch", "roll", "cx", "cy", "scale"];
  const med = GazeCore.med;
  const clamp = (v, a, b) => Math.max(a, Math.min(b, v));

  let S = 128, J = null, eyeModel = null, LTensor = null, NHWC = false, V = null;
  let lastScore = 0, why = "", initPromise = null, error = null, info = "", usedAccel = "", lastGaze = null;
  let apiMode = false, remoteReady = false;
  const hasInferenceModel = () => (apiMode && remoteReady) || !!eyeModel;

  // (read by gaze-metrics.js) 
  const stats = { runs: 0, ok: 0, miss: 0, err: 0, recent: [], eye: { L: { tried: 0, found: 0, closed: 0, miss: 0 }, R: { tried: 0, found: 0, closed: 0, miss: 0 } } };
  let lastGazeAt = 0; // performance.now() when the last YOLO run finished
  let lastRunMs = 0;
  let lastInferenceEndedAt = 0;
  const noteRun = (ms, found) => {
    stats.runs++;
    if (found) stats.ok++; else stats.miss++;
    stats.recent.push(ms);
    if (stats.recent.length > 300) stats.recent.shift();
  };

  // GPU-reset recovery state
  let recovering = null;   // Promise while the model is being rebuilt
  let gpuLosses = 0;
  let wasmRecoveryAttempts = 0;
  let recoveryAwaitingInference = false;
  let failed = false;      // true only if even the CPU fallback could not load
  let litert = null;       // LiteRT module, loaded once and reused
  let disposed = false;
  let disposePending = false;

  class GpuLost extends Error {}
  const isGpuLoss = (e) => {
    const m = String((e && e.message) || e || "");
    return (
      (m.includes("Device") && m.includes("lost")) ||
      m.includes("mapAsync") ||
      m.includes("DXGI") ||
      (e && e.name === "OperationError")
    );
  };

  const cc = document.createElement("canvas");
  cc.width = cc.height = S;
  const cctx = cc.getContext("2d", { willReadFrequently: true });
  cctx.imageSmoothingEnabled = true;
  cctx.imageSmoothingQuality = "high";
  const snap = document.createElement("canvas");
  const snapCtx = snap.getContext("2d");
  // NB: resizing the canvas in load() resets these two settings, exactly like in the test page.
  // Left as-is on purpose so the features match what you validated there.

  const shapeOf = (d) => (d && d.shape ? Array.from(d.shape) : null);

  // model loading
  async function getLiteRt() {
    if (!litert) {
      const m = await import(cfg.litertBase + "/+esm");
      await m.loadLiteRt(cfg.litertBase + "/wasm/");
      litert = m;
    }
    return litert;
  }

  // Compile the model with the first accelerator in `accels` that works.
  async function compile(accels) {
    if (disposed) return;
    const m = await getLiteRt();
    let lastErr = null;
    for (const accel of accels) {
      try {
        if (disposed) return;
        if (accel === "webgpu") {
          if (!navigator.gpu) throw new Error("WebGPU is unavailable");
          const adapter = await navigator.gpu.requestAdapter();
          if (!adapter) throw new Error("no WebGPU adapter");
        }
        const model = await m.loadAndCompile(cfg.modelUrl, { accelerator: accel });
        if (disposed) {
          try { model?.delete?.(); } catch (_) {}
          return;
        }
        eyeModel = model;
        usedAccel = accel;
        LTensor = m.Tensor;
        return;
      } catch (e) {
        lastErr = e;
        console.warn(`YoloEye: ${accel} failed:`, e);
      }
    }
    throw lastErr || new Error("Eye model could not be loaded");
  }

  async function load() {
    const jr = await fetch(cfg.jsonUrl);
    if (disposed) return;
    if (!jr.ok) throw new Error(`Could not load ${cfg.jsonUrl} (HTTP ${jr.status})`);
    J = await jr.json();
    S = J.imgsz || 128;
    cc.width = cc.height = S;

    apiMode = window.GazeInferenceApi?.enabled() === true;
    if (apiMode) {
      if (typeof window.GazeInferenceApi?.getModelInfo !== "function") {
        throw new Error("The shared gaze inference API client did not load.");
      }
      const modelInfo = await window.GazeInferenceApi.getModelInfo();
      if (disposed) return;
      const inputShape = Array.isArray(modelInfo?.inputShape)
        ? modelInfo.inputShape.map(Number)
        : [];
      if (inputShape.length !== 4 || inputShape[0] !== 1) {
        throw new Error("The gaze API returned an invalid YOLO input shape.");
      }
      NHWC = inputShape[3] === 3 && inputShape[1] !== 3;
      const modelSize = NHWC ? inputShape[1] : inputShape[2];
      if (
        !Number.isInteger(modelSize) ||
        modelSize < 1 ||
        inputShape[NHWC ? 2 : 3] !== modelSize ||
        (NHWC ? inputShape[3] : inputShape[1]) !== 3 ||
        modelSize !== S
      ) {
        throw new Error("The gaze API YOLO input does not match the eye model metadata.");
      }
      remoteReady = true;
      info = `Eye model inference API ready (${modelInfo.modelVersion || "YOLO"}).`;
      return;
    }

    await compile(cfg.accelerators);
    if (disposed || !eyeModel) return;

    remoteReady = false;
    info = `Eye model loaded (${usedAccel}).`;
    try {
      const inS = shapeOf(eyeModel.getInputDetails?.()[0]);
      if (inS && inS.length === 4) {
        NHWC = inS[3] === 3 && inS[1] !== 3;
        const ms = NHWC ? inS[1] : inS[2];
        info += `\nmodel input ${JSON.stringify(inS)} -> ${NHWC ? "NHWC" : "NCHW"}, page crop ${S}`;
        if (ms !== S) info += `\n!! model wants ${ms}px but eye_keypoint_names.json imgsz is ${S}`;
      }
    } catch (e) {
      console.warn("YoloEye: could not read model details:", e);
    }
    if (DEBUG) console.log(info);
  }

  function startRecovery(reason, err, accels) {
    if (disposed || recovering) return;
    console.error(`YoloEye: ${reason}; rebuilding on ${accels.join(", ")}…`, err);

    const old = eyeModel;
    eyeModel = null;
    lastResult = null;
    try { old?.delete?.(); } catch (_) {}
    recoveryAwaitingInference = true;
    reset();

    recovering = compile(accels)
      .then(() =>
        console.warn(
          `YoloEye: model rebuilt on ${usedAccel}; waiting for the first successful inference.`,
        ),
      )
      .catch((e) => {
        if (disposed) return;
        failed = true;
        error = e;
        console.error("YoloEye: recovery failed:", e);
      })
      .finally(() => { recovering = null; });
  }

  // Called when the GPU resets mid-exam: drop the dead model and rebuild in the background.
  function handleGpuLoss(err) {
    if (disposed || recovering) return;
    gpuLosses++;
    const accels = gpuLosses <= cfg.gpuRetries ? cfg.accelerators : ["wasm"];
    startRecovery(`GPU device lost (#${gpuLosses})`, err, accels);
  }

  function handleWasmFailure(err) {
    if (disposed || recovering) return;
    wasmRecoveryAttempts++;
    if (wasmRecoveryAttempts > 1) {
      failed = true;
      error = err;
      console.error("YoloEye: WASM inference failed after a rebuild; eye tracking is unavailable.", err);
      return;
    }
    startRecovery("WASM inference failed", err, ["wasm"]);
  }

  function init(opts = {}) {
    if (disposed) return Promise.reject(new Error("YoloEye has been disposed"));
    Object.assign(cfg, opts);
    if (!initPromise) {
      initPromise = load().catch((e) => {
        error = e;
        initPromise = null; // allow a retry
        console.error("YoloEye init failed:", e);
        throw e;
      });
    }
    return initPromise;
  }

  function dispose() {
    if (disposed) return;
    disposed = true;
    remoteReady = false;
    visibilityCacheAt = 0;
    visibilityCache = null;
    lastGaze = null;
    lastGazeAt = 0;
    if (busy) {
      disposePending = true;
      return;
    }
    releaseModel();
  }

  function releaseModel() {
    const model = eyeModel;
    eyeModel = null;
    lastResult = null;
    lastGaze = null;
    disposePending = false;
    try { model?.delete?.(); } catch (e) {
      console.warn("YoloEye: failed to release the eye model:", e);
    }
  }

  //crop + inference
  function eyeM(A, B, flip) {
    const cx = (A.x + B.x) / 2, cy = (A.y + B.y) / 2, w = Math.hypot(B.x - A.x, B.y - A.y), ang = Math.atan2(B.y - A.y, B.x - A.x);
    const s = S / (w * J.K), c = Math.cos(-ang), n = Math.sin(-ang), f = flip ? -1 : 1;
    const a = s * f * c, b = -s * f * n, d = s * n, e = s * c;
    return { M: [a, b, J.center_px[0] - (a * cx + b * cy), d, e, J.center_px[1] - (d * cx + e * cy)], w, ang };
  }
  function unmap(M, x, y) {
    const det = M[0] * M[4] - M[1] * M[3], dx = x - M[2], dy = y - M[5];
    return { x: (M[4] * dx - M[1] * dy) / det, y: (-M[3] * dx + M[0] * dy) / det };
  }
  function cropTensor(M) {
    cctx.setTransform(1, 0, 0, 1, 0, 0);
    cctx.fillStyle = "#727272";
    cctx.fillRect(0, 0, S, S);
    cctx.setTransform(M[0], M[3], M[1], M[4], M[2], M[5]);
    cctx.drawImage(V, 0, 0, V.videoWidth || V.width, V.videoHeight || V.height);
    const d = cctx.getImageData(0, 0, S, S).data, n = S * S, t = new Float32Array(3 * n);
    if (NHWC) for (let i = 0; i < n; i++) {
      const gray = (0.299 * d[4 * i] + 0.587 * d[4 * i + 1] + 0.114 * d[4 * i + 2]) / 255;
      t[3 * i] = gray; t[3 * i + 1] = gray; t[3 * i + 2] = gray;
    }
    else for (let i = 0; i < n; i++) {
      const gray = (0.299 * d[4 * i] + 0.587 * d[4 * i + 1] + 0.114 * d[4 * i + 2]) / 255;
      t[i] = gray; t[n + i] = gray; t[2 * n + i] = gray;
    }
    return t;
  }
  let inferenceSeq = 0;
  async function infer(t, lab, M) {
    let f;
    if (apiMode && remoteReady) {
      f = await window.GazeInferenceApi.inferYolo(t, S, NHWC);
    } else {
      if (!eyeModel) throw new GpuLost("model not available");
      const inp = new LTensor(t, NHWC ? [1, S, S, 3] : [1, 3, S, S]);
      let out;
      try {
        out = await eyeModel.run([inp]);
        f = Float32Array.from(await out[0].data());
      } catch (e) {
        if (usedAccel === "webgpu" && isGpuLoss(e)) {
          handleGpuLoss(e);
          throw new GpuLost("GPU device lost");
        }
        if (usedAccel === "wasm") handleWasmFailure(e);
        throw e;
      } finally {
        try { inp.delete(); } catch (_) {}
        try { out && out.forEach((o) => o.delete()); } catch (_) {}
      }
    }
    if (usedAccel === "wasm") wasmRecoveryAttempts = 0;
    if (recoveryAwaitingInference) {
      recoveryAwaitingInference = false;
      console.warn(`YoloEye: recovered on ${usedAccel}; inference is working again.`);
    }
    const NC = NK * 3;
    let rows, get, ks;
    if (f.length % (5 + NC) === 0 && f.length % (6 + NC) !== 0) { rows = f.length / (5 + NC); get = (r, c) => f[c * rows + r]; ks = 5; }
    else { rows = f.length / (6 + NC); get = (r, c) => f[r * (6 + NC) + c]; ks = 6; }
    let bi = 0, bs = -1;
    for (let r = 0; r < rows; r++) { const s = get(r, 4); if (s > bs) { bs = s; bi = r; } }
    lastScore = bs;
    if (bs < CONF) {
      if (DEBUG) console.info(`[YOLO-eye #${++inferenceSeq}] ${lab} inference`, {
          confidence: Number.isFinite(bs) ? `${(bs * 100).toFixed(1)}%` : "unavailable",
          threshold: `${(CONF * 100).toFixed(1)}%`,
          detected: false,
          accelerator: usedAccel,
        });
      return null;
    }
    const k = [];
    for (let j = 0; j < NK; j++) k.push([get(bi, ks + 3 * j), get(bi, ks + 3 * j + 1), get(bi, ks + 3 * j + 2)]);
    const normalized = Math.max(...k.map((p) => Math.max(Math.abs(p[0]), Math.abs(p[1])))) <= 2;
    if (normalized) k.forEach((p) => { p[0] *= S; p[1] *= S; });
    // detection box in crop pixels as [x1, y1, x2, y2]. 5+NC layout = cx,cy,w,h ; 6+NC layout = x1,y1,x2,y2
    let b = [get(bi, 0), get(bi, 1), get(bi, 2), get(bi, 3)];
    if (normalized) b = b.map((v) => v * S);
    const box = ks === 5 ? [b[0] - b[2] / 2, b[1] - b[3] / 2, b[0] + b[2] / 2, b[1] + b[3] / 2] : b;
    if (DEBUG) {
      const corners = [[box[0], box[1]], [box[2], box[1]], [box[2], box[3]], [box[0], box[3]]]
        .map(([x, y]) => unmap(M, x, y));
      const xs = corners.map((point) => point.x), ys = corners.map((point) => point.y);
      const kpConfidence = k.reduce((total, point) => total + clamp(point[2], 0, 1), 0) / k.length;
      const left = Math.min(...xs), top = Math.min(...ys);
      console.info(`[YOLO-eye #${++inferenceSeq}] ${lab} inference`, {
        confidence: `${(bs * 100).toFixed(1)}%`,
        keypointConfidence: `${(kpConfidence * 100).toFixed(1)}%`,
        detected: true,
        cropBox: { x: box[0], y: box[1], width: box[2] - box[0], height: box[3] - box[1] },
        cameraBox: { x: left, y: top, width: Math.max(...xs) - left, height: Math.max(...ys) - top },
        accelerator: usedAccel,
      });
    }
    return { score: bs, k, box };
  }
  async function runEye(lab, A, B) {
    const { M, w, ang } = eyeM(A, B, FLIP[lab]);
    const res = await infer(cropTensor(M), lab, M);
    return res && { ...res, M, w, ang, flip: FLIP[lab], A, B };
  }
  // same eye, crop nudged by v = [shift x, shift y (eye-widths), zoom]
  function runVariant(lab, A, B, v) {
    const w = Math.hypot(B.x - A.x, B.y - A.y), cx = (A.x + B.x) / 2 + v[0] * w, cy = (A.y + B.y) / 2 + v[1] * w;
    const hx = ((B.x - A.x) / 2) * v[2], hy = ((B.y - A.y) / 2) * v[2];
    return runEye(lab, { x: cx - hx, y: cy - hy }, { x: cx + hx, y: cy + hy });
  }

  // OLD reference (cfg.ref === "yolo", fuse off): iris offset in IMAGE axes (eye-widths),
  // x vs YOLO corner midpoint, y vs centre of YOLO's lid opening
  function eyeOff(r) {
    const k = r.k, cl = k[J.idx.corner_left], cr = k[J.idx.corner_right];
    const wc = Math.max(Math.hypot(cr[0] - cl[0], cr[1] - cl[1]), 1);
    const mean = (ids) => [ids.reduce((s, i) => s + k[i][0], 0) / ids.length, ids.reduce((s, i) => s + k[i][1], 0) / ids.length];
    let yIds = J.iris_idx;
    if (IRIS_Y_NO_TB) { const side = yIds.filter((i) => !/top|bottom/.test(J.names[i])); if (side.length) yIds = side; }
    const irisX = mean(J.iris_idx)[0], irisY = mean(yIds)[1], up = mean(J.upper_idx), lo = mean(J.lower_idx);
    let fx = (irisX - (cl[0] + cr[0]) / 2) / wc;
    const fy = (irisY - (up[1] + lo[1]) / 2) / wc;
    if (r.flip) fx = -fx;
    const c = Math.cos(r.ang), s = Math.sin(r.ang); // undo the crop rotation -> camera axes
    return { ox: c * fx - s * fy, oy: s * fx + c * fy };
  }
  function eyeQuality(r) {
    const core = [...J.iris_idx, J.idx.corner_left, J.idx.corner_right];
    const kc = clamp(core.reduce((s, i) => s + r.k[i][2], 0) / core.length, 0, 1);
    return r.score * kc * clamp((r.ear - cfg.blinkEar) / 0.10, 0, 1);
  }

  // FUSION helpers
  // MediaPipe eye-aspect-ratio for one eye (lid opening / eye width)
  const earOf = (lab, lm, W, H) => {
    const [a, b, u, l] = EYES[lab];
    return Math.hypot((lm[u].x - lm[l].x) * W, (lm[u].y - lm[l].y) * H) /
      (Math.hypot((lm[b].x - lm[a].x) * W, (lm[b].y - lm[a].y) * H) || 1);
  };
  // MediaPipe corner midpoint, eye width (px) and MediaPipe iris offset, all in camera pixels / image axes
  function mpGeom(lab, lm, W, H) {
    const [a, b] = EYES[lab], I = lm[IRIS[lab]];
    const ax = lm[a].x * W, ay = lm[a].y * H, bx = lm[b].x * W, by = lm[b].y * H;
    const w = Math.hypot(bx - ax, by - ay) || 1, mx = (ax + bx) / 2, my = (ay + by) / 2;
    return { w, mx, my, ox: (I.x * W - mx) / w, oy: (I.y * H - my) / w };
  }
  // YOLO iris centre in CAMERA pixels (along-eye from all iris points, across-eye from the side points only)
  function yoloIrisPx(r) {
    const k = r.k, mean = (ids, c) => ids.reduce((s, i) => s + k[i][c], 0) / ids.length;
    let yIds = J.iris_idx;
    if (IRIS_Y_NO_TB) { const side = yIds.filter((i) => !/top|bottom/.test(J.names[i])); if (side.length) yIds = side; }
    return unmap(r.M, mean(J.iris_idx, 0), mean(yIds, 1));
  }

  // Slowly-varying bias per eye: (YOLO iris - MediaPipe iris), both vs MediaPipe corners.
  const newFz = () => ({ bx: 0, by: 0, n: 0, t: 0, rej: 0, skip: 0, seed: [] });
  const fz = { L: newFz(), R: newFz() };
  let warmed = false, warmSince = 0;

  function fuseUpdate(lab, dx, dy, now, q, ear) {
    if (runMaxSpeed > HEAD_SPEED_MAX) return;
    if (q < cfg.fuseMinQ || ear < cfg.fuseMinEar) return;
    const f = fz[lab];
    if (f.skip < cfg.fuseSkipFirst) { f.skip++; return; }
    if (f.n === 0) {
      f.seed.push([dx, dy]);
      if (f.seed.length > cfg.fuseSeedN) f.seed.shift();
      if (f.seed.length < cfg.fuseSeedN) return;
      const mx = med(f.seed.map((s) => s[0])), my = med(f.seed.map((s) => s[1]));
      const spread = Math.max(...f.seed.map((s) => Math.hypot(s[0] - mx, s[1] - my)));
      if (spread > cfg.fuseSeedSpread) return;
      f.bx = mx; f.by = my; f.n = cfg.fuseSeedN; f.t = now; f.rej = 0; f.seed = [];
      return;
    }
    if (Math.hypot(dx - f.bx, dy - f.by) > cfg.fuseGate) {
      if (++f.rej < 10) return;
      f.bx = dx; f.by = dy; f.n = 1; f.t = now; f.rej = 0;
      return;
    }
    f.rej = 0;
    const k = Math.max(1 - Math.exp(-(now - f.t) / cfg.fuseTau), 1 / (f.n + 1));
    f.bx += k * (dx - f.bx);
    f.by += k * (dy - f.by);
    f.n++;
    f.t = now;
  }

  // Every camera frame: MediaPipe iris + YOLO's bias, both eyes weighted by how open they are.
  function fusedFrame(lm, W, H) {
    const ready = Object.keys(EYES).filter((lab) => fz[lab].n > 0);
    if (!ready.length) return null;
    if (!warmed) {
      const now = performance.now();
      if (!warmSince) warmSince = now;
      if (ready.length < 2 && now - warmSince < cfg.fuseWarmMaxMs) return null;
      warmed = true;
    }
    const qualityByEye = new Map((lastGaze?.per || []).map((eye) => [eye.lab, eye.q]));
    let sx = 0, sy = 0, sp = 0, sw = 0;
    for (const lab of ready) {
      const f = fz[lab];
      const quality = qualityByEye.get(lab);
      if (!Number.isFinite(quality) || quality < cfg.fuseMinQ) continue;
      const g = mpGeom(lab, lm, W, H);
      const openWeight = clamp((earOf(lab, lm, W, H) - cfg.blinkEar) / 0.10, 0.05, 1);
      const qualityWeight = clamp(quality, 0, 1) ** 2;
      const wt = openWeight * qualityWeight;
      sx += wt * (g.ox + f.bx);
      sy += wt * (g.oy + f.by);
      sp += wt * g.w;
      sw += wt;
    }
    return sw ? { ox: sx / sw, oy: sy / sw, eyePx: sp / sw } : null;
  }

  const trk = {}; // locked crop box per eye: { A, B (box corners, camera px), cA, cB (averaged raw corners), t, miss, rc }
  let busy = false; // prevent concurrent YOLO runs (one shared crop canvas)
  const HEAD_SPEED_MAX = 0.5; // rad/s. Lower = more strict
  let hPrev = null, headSpeed = 0, runMaxSpeed = 0;

  // Box that stays put. Returns the locked box; it only moves when the eye really moved.
  function lockBox(lab, A, B, now) {
    const L = trk[lab];
    if (!L || now - L.t > 500) return (trk[lab] = { A, B, cA: A, cB: B, t: now, miss: 0, rc: 0 }); // first frame / after a gap
    const k = 0.3; // light average of the raw corners so one noisy frame can't trigger a move
    L.cA = { x: L.cA.x + (A.x - L.cA.x) * k, y: L.cA.y + (A.y - L.cA.y) * k };
    L.cB = { x: L.cB.x + (B.x - L.cB.x) * k, y: L.cB.y + (B.y - L.cB.y) * k };
    L.t = now;
    const lw = Math.hypot(L.B.x - L.A.x, L.B.y - L.A.y) || 1;
    const cw = Math.hypot(L.cB.x - L.cA.x, L.cB.y - L.cA.y) || 1;
    const shift = Math.hypot((L.cA.x + L.cB.x - L.A.x - L.B.x) / 2, (L.cA.y + L.cB.y - L.A.y - L.B.y) / 2) / lw;
    let da = Math.atan2(L.cB.y - L.cA.y, L.cB.x - L.cA.x) - Math.atan2(L.B.y - L.A.y, L.B.x - L.A.x);
    da = Math.atan2(Math.sin(da), Math.cos(da));
    if (shift > cfg.boxMove || Math.abs(cw / lw - 1) > cfg.boxScale || Math.abs(da) > cfg.boxAngle) {
      L.A = L.cA; // the eye really moved: take the new position and hold it again
      L.B = L.cB;
    }
    return L;
  }

  // YOLO's own corners say the eye sits off-centre in the box: move the box onto them.
  function recenterBox(lab, r, A, B, now) {
    const L = trk[lab];
    if (!L || now - L.rc < 400) return; // (cooldown: never chase YOLO's corners every frame)
    const kl = r.k[J.idx.corner_left], kr = r.k[J.idx.corner_right];
    if (kl[2] < KCONF || kr[2] < KCONF) return;
    const p1 = unmap(r.M, kl[0], kl[1]), p2 = unmap(r.M, kr[0], kr[1]);
    const [A2, B2] = r.flip ? [p2, p1] : [p1, p2];
    const w = Math.hypot(B.x - A.x, B.y - A.y) || 1, w2 = Math.hypot(B2.x - A2.x, B2.y - A2.y);
    if (Math.abs(w2 / w - 1) > 0.3) return; // implausible corners
    const off = Math.hypot((A2.x + B2.x - A.x - B.x) / 2, (A2.y + B2.y - A.y - B.y) / 2) / w;
    if (off > cfg.boxRecenter) { L.A = A2; L.B = B2; L.cA = A2; L.cB = B2; L.rc = now; }
  }

  async function yoloEye(lab, [a, b, u, l], lm, W, H) {
    const P = (i) => ({ x: lm[i].x * W, y: lm[i].y * H });
    const ear = earOf(lab, lm, W, H);
    stats.eye[lab].tried++;
    if (ear < cfg.blinkEar) { stats.eye[lab].closed++; why += `${lab}: eye closed (ear ${ear.toFixed(2)}) `; return null; }
    const nowT = performance.now();
    const { A, B } = lockBox(lab, P(a), P(b), nowT); // stays put until the eye really moves
    let r = await runEye(lab, A, B);
    if (!r) {
      stats.eye[lab].miss++;
      why += `${lab}: model score ${lastScore.toFixed(3)} < ${CONF} `;
      if (trk[lab] && ++trk[lab].miss >= cfg.boxMissMax) delete trk[lab]; // lost the eye: re-find it from the face landmarks
      return null;
    }
    if (trk[lab]) trk[lab].miss = 0;
    stats.eye[lab].found++;
    recenterBox(lab, r, A, B, nowT); // eye drifted off-centre in the box: re-centre on what YOLO found
    if (cfg.refine) {
      const p1 = unmap(r.M, ...r.k[J.idx.corner_left].slice(0, 2)), p2 = unmap(r.M, ...r.k[J.idx.corner_right].slice(0, 2));
      const [A2, B2] = r.flip ? [p2, p1] : [p1, p2];
      if (Math.abs(Math.hypot(B2.x - A2.x, B2.y - A2.y) / Math.hypot(B.x - A.x, B.y - A.y) - 1) < 0.3) {
        const r2 = await runEye(lab, A2, B2);
        if (r2 && r2.score >= r.score * 0.8) r = r2;
      }
    }
    const rs = [r]; // test-time averaging: nudged crops, same eye
    for (const v of VARS.slice(0, Math.max(0, cfg.tta - 1))) {
      const rv = await runVariant(lab, r.A, r.B, v);
      if (rv && rv.score >= r.score * 0.8) rs.push(rv);
    }
    rs.forEach((x) => (x.ear = ear));
    const offs = rs.map((x) => eyeOff(x)), mean = (k) => offs.reduce((s, o) => s + o[k], 0) / offs.length;
    let ox = mean("ox"), oy = mean("oy");
    const q = rs.reduce((s, x) => s + eyeQuality(x), 0) / rs.length;

    if (cfg.fuse || cfg.ref === "mp") {
      // Measure YOLO's iris against MediaPipe's corners instead of YOLO's own corners / lids.
      const g = mpGeom(lab, lm, W, H), p = yoloIrisPx(r);
      ox = (p.x - g.mx) / g.w;
      oy = (p.y - g.my) / g.w;
      if (cfg.fuse) fuseUpdate(lab, ox - g.ox, oy - g.oy, performance.now(), q, ear);
    }
    return { lab, ox, oy, q, r, eyePx: r.w };
  }
  async function yoloGaze(lm, W, H) {
    why = "";
    const per = [];
    for (const [lab, ids] of Object.entries(EYES)) { const e = await yoloEye(lab, ids, lm, W, H); if (e) per.push(e); }
    if (!per.length) return null;
    let use = per, note = per.length > 1 ? "eyes agree" : "one eye";
    // (non-fusion modes only matter here; in fusion mode the per-eye bias is already updated above)
    if (per.length === 2) {
      const dx = Math.abs(per[0].ox - per[1].ox);
      const dy = Math.abs(per[0].oy - per[1].oy);
      if (dx > cfg.disagree || dy > cfg.disagree) {
        use = [per[0].q >= per[1].q ? per[0] : per[1]];
        note = `DISAGREE ${dx > cfg.disagree ? "x" : ""}${dx > cfg.disagree && dy > cfg.disagree ? "+" : ""}${dy > cfg.disagree ? "y" : ""} -> ${use[0].lab}`;
      }
    }
    const ws = use.map((p) => Math.max(p.q, 1e-3)), sw = ws.reduce((a, b) => a + b, 0);
    const avg = (k) => use.reduce((s, p, i) => s + p[k] * ws[i], 0) / sw;
    return { ox: avg("ox"), oy: avg("oy"), eyePx: avg("eyePx"), per, note };
  }

  // Same shape as GazeCore.extract (ear, yaw, pitch, roll, cx, cy, scale) except:
  // ox / oy are the EYE-ONLY iris offsets (head compensation happens in the smoother)
  // eyePx is the eye width in camera pixels (used to smooth small/far eyes harder)
  // null = no usable result yet
  let lastResult = null;

  function extractFused(lm, W, H, video) {
    if (disposed) return null;
    const h = GazeCore.extract(lm, W, H);
    const tN = performance.now();
    if (hPrev) {
      const dt = Math.max((tN - hPrev.t) / 1000, 1e-3);
      const v = Math.hypot(h.yaw - hPrev.yaw, h.pitch - hPrev.pitch) / dt;
      headSpeed += 0.3 * (v - headSpeed);
    }
    hPrev = { t: tN, yaw: h.yaw, pitch: h.pitch };
    runMaxSpeed = Math.max(runMaxSpeed, headSpeed);
    
    //Use exam-defined interval if available, otherwise use config default
    const inferenceIntervalMs = typeof EXAM_INFERENCE_INTERVAL_MS !== 'undefined' 
      ? EXAM_INFERENCE_INTERVAL_MS 
      : cfg.inferenceIntervalMs;
    
    if (
      hasInferenceModel() &&
      !recovering &&
      !failed &&
      !busy &&
      tN - lastInferenceEndedAt >= Math.max(inferenceIntervalMs, lastRunMs)
    ) {
      busy = true;
      if (snap.width !== video.videoWidth || snap.height !== video.videoHeight) {
        snap.width = video.videoWidth;
        snap.height = video.videoHeight;
      }
      snapCtx.drawImage(video, 0, 0);
      V = snap;
      runMaxSpeed = headSpeed;
      const tRun = performance.now();
      yoloGaze(lm, W, H)
        .then((g) => {
          const finishedAt = performance.now();
          lastRunMs = finishedAt - tRun;
          if (!disposed) {
            lastGaze = g;
            lastGazeAt = finishedAt;
            noteRun(lastRunMs, !!g);
          }
        })
        .catch((e) => { stats.err++; if (!(e instanceof GpuLost)) console.error("YOLO eye failed:", e); })
        .finally(() => {
          busy = false;
          lastRunMs = performance.now() - tRun;
          lastInferenceEndedAt = performance.now();
          if (disposePending) releaseModel();
        });
    }
    const f = fusedFrame(lm, W, H);
    if (!f) return null; // no bias learned yet (first YOLO frame, or eyes closed so far)
    return { ear: h.ear, ox: f.ox, oy: f.oy, yaw: h.yaw, pitch: h.pitch, roll: h.roll, cx: h.cx, cy: h.cy, scale: h.scale, eyePx: f.eyePx };
  }

  // non-fusion modes: original behaviour (async, features only update when YOLO finishes)
  async function extractYolo(lm, W, H, video) {
    if (disposed) return null;
    if (recovering || failed) return null; // rebuilding (or dead): skip frames quietly
    if (!hasInferenceModel()) return lastResult;
    if (busy) return lastResult;

    busy = true;
    try {
      V = video;
      const tRun = performance.now();
      const g = await yoloGaze(lm, W, H);
      lastGaze = g;
      lastGazeAt = performance.now();
      noteRun(lastGazeAt - tRun, !!g);
      if (!g) return lastResult;
      const h = GazeCore.extract(lm, W, H);
      lastResult = { ear: h.ear, ox: g.ox, oy: g.oy, yaw: h.yaw, pitch: h.pitch, roll: h.roll, cx: h.cx, cy: h.cy, scale: h.scale, eyePx: g.eyePx };
      return lastResult;
    } catch (e) {
      if (e instanceof GpuLost) return null; // recovery already started; just skip this frame
      throw e;
    } finally {
      busy = false;
      if (disposePending) releaseModel();
    }
  }

  const extract = (lm, W, H, video) => (cfg.fuse ? extractFused(lm, W, H, video) : extractYolo(lm, W, H, video));

  // forget learned bias + crop tracker (call after the face was gone for a while)
  function reset() {
    fz.L = newFz();
    fz.R = newFz();
    visibilityCacheAt = 0;
    visibilityCache = null;
    lastGaze = null;
    lastGazeAt = 0;
    warmed = false;
    warmSince = 0;
    for (const k of Object.keys(trk)) delete trk[k];
    lastResult = null;
    hPrev = null;
    headSpeed = 0;
    runMaxSpeed = 0;
  }

  // smoothing (drop-in for GazeCore.makeSmoother)
  // heavy smoothing while the eye is still (kills jitter), light while it moves (no lag)
  class OneEuro {
    constructor() { this.x = null; this.dx = 0; this.t = 0; }
    static a(c, dt) { return 1 / (1 + 1 / (2 * Math.PI * c) / dt); }
    f(x, t, minC, beta) {
      if (this.x === null) { this.x = x; this.t = t; return x; }
      const dt = Math.max((t - this.t) / 1000, 1e-3);
      this.t = t;
      this.dx += OneEuro.a(1, dt) * ((x - this.x) / dt - this.dx);
      this.x += OneEuro.a(minC + beta * Math.abs(this.dx), dt) * (x - this.x);
      return this.x;
    }
  }

  function makeSmoother(tauMs = 250, avgN = 9) {
    const s = { init: false, t: 0 };
    let hist = { ox: [], oy: [] };
    let euro = { ox: new OneEuro(), oy: new OneEuro() };
    const hh = [];
    const fn = (raw, now) => {
      // Head-compensate each frame FIRST (same frame as the eye measurement), then filter the combined signal.
      // Subtracting a separately smoothed yaw/pitch made the dot swing whenever the head moved, because the
      // head filter and the eye filter lag by different amounts. Steady-state values are unchanged.
      hh.push({ t: now, yaw: raw.yaw, pitch: raw.pitch });
      while (hh.length > 1 && hh[1].t <= now - cfg.headCompDelay) hh.shift();
      const r = {
        ...raw,
        ox: raw.ox - EYE_PER_RAD * hh[0].yaw,
        oy: raw.oy - EYE_PER_RAD * hh[0].pitch,
      };
      for (const k of ["ox", "oy"]) {
        hist[k].push(r[k]);
        if (hist[k].length > avgN) hist[k].shift(); // configurable frame window
        const h = hist[k];
        // Use a mean for the short calibration/exam windows; retain median outlier rejection for longer windows.
        r[k] = avgN <= 3 ? h.reduce((a, b) => a + b, 0) / h.length : med(h);
      }
      if (!s.init) { HEAD.forEach((k) => (s[k] = r[k])); s.init = true; s.t = now; }
      const a = 1 - Math.exp(-(now - s.t) / tauMs);
      s.t = now;
      HEAD.forEach((k) => (s[k] += (r[k] - s[k]) * a)); // head features: plain smoothing
      const mc = cfg.minCut * clamp((raw.eyePx || REF_EYE_PX) / REF_EYE_PX, 0.4, 1); // small/far eyes - steadier
      const eox = euro.ox.f(r.ox, now, mc, cfg.beta), eoy = euro.oy.f(r.oy, now, mc, cfg.beta);
      // cheek-to-cheek width shrinks by cos(yaw) when the head turns: undo that so a head turn isn't read as "farther away"
      const scaleEff = s.scale / Math.max(Math.cos(s.yaw), 0.6);
      const ratio = cfg.distanceComp ? clamp(SCALE_REF / scaleEff, 0.4, 2.5) : 1; // screen offset grows with distance
      s.ox = eox * ratio; // eox/eoy are already head-compensated (see above)
      s.oy = eoy * ratio;
      s.ratio = ratio;
      return s;
    };
    fn.reset = () => {
      s.init = false;
      hist = { ox: [], oy: [] };
      euro = { ox: new OneEuro(), oy: new OneEuro() };
      hh.length = 0;
    };
    return fn;
  }

  // helpers
  // Settings that change what the features MEAN. Saved with the calibration and re-applied by the exam.
  const exportCfg = () => ({
    refine: cfg.refine,
    tta: cfg.tta,
    distanceComp: cfg.distanceComp,
    fuse: cfg.fuse,
    ref: cfg.ref,
    headCompDelay: cfg.headCompDelay,
    fuseTau: cfg.fuseTau,
  });
  function applyCfg(c) {
    if (!c) return;
    for (const k of ["refine", "tta", "distanceComp", "fuse", "ref", "headCompDelay", "fuseTau"])
      if (c[k] !== undefined) cfg[k] = c[k];
  }

  // draw the model keypoints of the last frame; sx, sy = canvas px per camera px
  function drawKeypoints(ctx, g = lastGaze, sx = 1, sy = 1) {
    if (!g) return;
    g.per.forEach((p) => p.r.k.forEach((k, j) => {
      if (k[2] < KCONF) return;
      const q = unmap(p.r.M, k[0], k[1]);
      ctx.fillStyle = `hsl(${j * 27},90%,60%)`;
      ctx.beginPath();
      ctx.arc(q.x * sx, q.y * sy, 2.5, 0, 7);
      ctx.fill();
    }));
  }

  // RED debug overlay: the model's eye box (solid) + its keypoints, per eye.
  // o: { sx, sy, ox, oy }  canvas px = camera px * s + o   (set these from the video's object-fit)
  // mirrored: true when the canvas is CSS-flipped (scaleX(-1)) so the label text is flipped back
  // maxAgeMs: hide when the last YOLO result is older than this (so it disappears while the eye is closed)
  // showCrop: also draw the dashed square that is fed to the model
  function drawYolo(ctx, g = lastGaze, o = {}) {
    const { sx = 1, sy = 1, ox = 0, oy = 0, mirrored = false, maxAgeMs = 400, showCrop = false, color = "#ff1a1a" } = o;
    if (!g || !g.per || !lastGazeAt || performance.now() - lastGazeAt > maxAgeMs) return;
    const P = (M, x, y) => { const q = unmap(M, x, y); return [q.x * sx + ox, q.y * sy + oy]; };
    const poly = (pts) => { ctx.beginPath(); pts.forEach(([x, y], i) => (i ? ctx.lineTo(x, y) : ctx.moveTo(x, y))); ctx.closePath(); ctx.stroke(); };
    ctx.save();
    ctx.lineJoin = "round";
    ctx.strokeStyle = color;
    for (const p of g.per) {
      const r = p.r;
      if (showCrop) {
        ctx.setLineDash([4, 3]); ctx.lineWidth = 1; ctx.globalAlpha = 0.6;
        poly([[0, 0], [S, 0], [S, S], [0, S]].map(([x, y]) => P(r.M, x, y)));
        ctx.setLineDash([]); ctx.globalAlpha = 1;
      }
      let tag = null;
      if (r.box) {
        const [x1, y1, x2, y2] = r.box;
        const c = [[x1, y1], [x2, y1], [x2, y2], [x1, y2]].map(([x, y]) => P(r.M, x, y));
        ctx.lineWidth = 2; poly(c);
        tag = c.reduce((a, b) => (b[1] < a[1] ? b : a)); // top-most corner
      }
      r.k.forEach((k) => {
        if (k[2] < KCONF) return;
        const [x, y] = P(r.M, k[0], k[1]);
        ctx.beginPath(); ctx.arc(x, y, 2.6, 0, 7);
        ctx.fillStyle = color; ctx.fill();
        ctx.lineWidth = 1; ctx.strokeStyle = "#fff"; ctx.stroke(); ctx.strokeStyle = color;
      });
      if (tag) {
        const kp = r.k.reduce((a, k) => a + clamp(k[2], 0, 1), 0) / r.k.length;
        const text = `YOLO-${p.lab} ${Math.round(r.score * 100)}% · kp ${Math.round(kp * 100)}%`; // box confidence · mean keypoint confidence
        ctx.save();
        ctx.translate(tag[0], tag[1] - 4);
        if (mirrored) ctx.scale(-1, 1);
        ctx.font = "bold 10px sans-serif";
        ctx.fillStyle = "rgba(0,0,0,.65)";
        ctx.fillRect(-2, -10, ctx.measureText(text).width + 4, 13);
        ctx.fillStyle = color;
        ctx.fillText(text, 0, 0);
        ctx.restore();
      }
    }
    ctx.restore();
  }

  let visibilityCanvas = null;
  let visibilityContext = null;
  let visibilityCacheAt = 0;
  let visibilityCache = null;
  let visibilityReadErrorLogged = false;

  function checkEyeVisibility(
    lm,
    W,
    H,
    video,
    maxAgeMs = Math.min(2500, Math.max(1000, lastRunMs * 2 + 500)),
  ) {
    const now = performance.now();
    if (!lastGazeAt || now - lastGazeAt > maxAgeMs) {
      return { visible: false, reason: "Eye tracking is not ready yet." };
    }
    if (visibilityCacheAt === lastGazeAt && visibilityCache) {
      return visibilityCache;
    }

    const eyes = lastGaze?.per || [];
    const byLabel = new Map(eyes.map((eye) => [eye.lab, eye]));
    const measuredEyes = ["L", "R"].map((lab) => byLabel.get(lab));
    const usableEyes = measuredEyes.filter(
      (eye) =>
        eye &&
        Number.isFinite(eye.q) &&
        eye.q >= cfg.fuseMinQ &&
        Number.isFinite(eye.r?.score) &&
        eye.r.score >= 0.15 &&
        Number.isFinite(eye.r?.ear) &&
        eye.r.ear >= cfg.blinkEar,
    );
    if (!usableEyes.length) {
      visibilityCache = {
        visible: false,
        reason: "Both eyes are not clearly detected. Keep them open and unobstructed.",
      };
      visibilityCacheAt = lastGazeAt;
      return visibilityCache;
    }

    if (
      !lm ||
      !Number.isFinite(W) ||
      !Number.isFinite(H) ||
      W < 1 ||
      H < 1 ||
      !video ||
      video.readyState < 2
    ) {
      visibilityCache = {
        visible: false,
        reason: "The camera image is not ready. Keep your eyes in view.",
      };
      visibilityCacheAt = lastGazeAt;
      return visibilityCache;
    }

    try {
      if (!visibilityCanvas) {
        visibilityCanvas = document.createElement("canvas");
        visibilityContext = visibilityCanvas.getContext("2d", {
          willReadFrequently: true,
        });
      }
      if (!visibilityContext) throw new Error("Could not read the camera image.");
      if (visibilityCanvas.width !== W || visibilityCanvas.height !== H) {
        visibilityCanvas.width = W;
        visibilityCanvas.height = H;
      }
      const measurements = usableEyes.map((eye) => {
        const [cornerA, cornerB, lidUpper, lidLower] = EYES[eye.lab];
        const point = (id) => ({
          x: lm[id].x * W,
          y: lm[id].y * H,
        });
        const a = point(cornerA);
        const b = point(cornerB);
        const upper = point(lidUpper);
        const lower = point(lidLower);
        const eyeWidth = Math.hypot(b.x - a.x, b.y - a.y);
        if (
          ![a.x, a.y, b.x, b.y, upper.x, upper.y, lower.x, lower.y, eyeWidth]
            .every(Number.isFinite) ||
          eyeWidth < 4
        ) {
          return null;
        }

        const centerX = (a.x + b.x) / 2;
        const centerY = (upper.y + lower.y) / 2;
        const roiWidth = eyeWidth * 1.15;
        const roiHeight = Math.max(eyeWidth * 0.5, Math.abs(lower.y - upper.y) * 2.5);
        const left = Math.max(0, Math.floor(centerX - roiWidth / 2));
        const top = Math.max(0, Math.floor(centerY - roiHeight / 2));
        const right = Math.min(W, Math.ceil(centerX + roiWidth / 2));
        const bottom = Math.min(H, Math.ceil(centerY + roiHeight / 2));
        const width = right - left;
        const height = bottom - top;
        if (width < 4 || height < 4) return null;

        visibilityContext.drawImage(
          video,
          left,
          top,
          width,
          height,
          left,
          top,
          width,
          height,
        );
        const pixels = visibilityContext.getImageData(left, top, width, height).data;
        const histogram = new Uint32Array(256);
        let total = 0;
        let count = 0;
        for (let i = 0; i < pixels.length; i += 4) {
          const luma = Math.round(
            0.2126 * pixels[i] + 0.7152 * pixels[i + 1] + 0.0722 * pixels[i + 2],
          );
          histogram[luma]++;
          total += luma;
          count++;
        }
        const percentile = (fraction) => {
          const target = Math.ceil(count * fraction);
          let accumulated = 0;
          for (let value = 0; value < histogram.length; value++) {
            accumulated += histogram[value];
            if (accumulated >= target) return value;
          }
          return 255;
        };
        const mean = total / count;
        const contrast = percentile(0.9) - percentile(0.1);
        return {
          lab: eye.lab,
          ox: eye.ox,
          oy: eye.oy,
          ear: eye.r.ear,
          mean,
          contrast,
        };
      });

      const imageVisible = measurements.some(
        (eye) => eye && eye.mean >= 20 && eye.contrast >= 8,
      );
      visibilityCache = imageVisible
        ? { visible: true, reason: null, eyes: measurements }
        : {
            visible: false,
            reason: "Improve the lighting so both eyes are clearly visible to the camera.",
            eyes: measurements,
          };
    } catch (error) {
      if (!visibilityReadErrorLogged) {
        console.warn("Could not verify eye visibility from the camera image:", error);
        visibilityReadErrorLogged = true;
      }
      visibilityCache = {
        visible: false,
        reason: "Could not verify eye visibility. Check the camera and lighting.",
      };
    }

    visibilityCacheAt = lastGazeAt;
    return visibilityCache;
  }

  return {
    cfg, init, dispose, extract, reset, makeSmoother, exportCfg, applyCfg, drawKeypoints, drawYolo,
    checkEyeVisibility,
    get debugEnabled() { return DEBUG; },
    get stats() { return stats; },
    get lastGazeAt() { return lastGazeAt; },
    get ready() { return remoteReady || !!eyeModel; },
    isReady() { return remoteReady || !!eyeModel; },
    isBusy() { return busy; }, // YOLO is processing a frame (in fusion mode this does NOT block features)
    get error() { return error; },
    get info() { return info; },
    get why() { return why; },
    get lastGaze() { return lastGaze; },
    get fusion() { return { L: { ...fz.L }, R: { ...fz.R } }; }, // debug: learned bias per eye (eye-widths)
    get accelerator() { return usedAccel; },
    get status() { return failed ? "failed" : recovering ? "recovering" : remoteReady || eyeModel ? "ok" : "loading"; },
    get gpuLosses() { return gpuLosses; },
  };
})();