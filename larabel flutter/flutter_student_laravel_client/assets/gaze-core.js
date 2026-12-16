// gaze-core.js — shared by gaze-calibration.html and exam.html
// Load it BEFORE each page's own script:  <script src="gaze-core.js"></script>
// The old code only learned f and then added a hand-tuned head term. Here BOTH
// parts are learned from data, so the head term is correct by construction.

const GazeCore = (() => {
  const VERSION = 4; // calibration rows are required for online click learning + YOLO features differ from MediaPipe
  const R_EYE = { a: 33, b: 133, iris: 468, up: 159, low: 145 };
  const L_EYE = { a: 362, b: 263, iris: 473, up: 386, low: 374 };

  const HEAD_KEYS = ["yaw", "pitch", "roll", "cx", "cy", "scale"];
  const KEYS = ["ox", "oy", ...HEAD_KEYS];
  const RIDGE_EYE = 0.02;
  const RIDGE_HEAD = 0.3; // head terms are regularised harder
  const HEAD_CLAMP = 3; // std-devs; stops wild extrapolation on extreme poses
  // Minimum "typical spread" per head feature (yaw,pitch,roll rad; cx,cy,scale frame fractions).
  // Without head-move data the calibration rows barely vary in these, and dividing by a tiny
  const HEAD_SD_FLOOR = [0.1, 0.1, 0.1, 0.05, 0.05, 0.03];


  const sub = (a, b) => [a[0] - b[0], a[1] - b[1], a[2] - b[2]];
  const dot3 = (a, b) => a[0] * b[0] + a[1] * b[1] + a[2] * b[2];
  const cross = (a, b) => [
    a[1] * b[2] - a[2] * b[1],
    a[2] * b[0] - a[0] * b[2],
    a[0] * b[1] - a[1] * b[0],
  ];
  const unit = (a) => {
    const n = Math.hypot(a[0], a[1], a[2]) || 1;
    return [a[0] / n, a[1] / n, a[2] / n];
  };
  const med = (a) => {
    const s = [...a].sort((x, y) => x - y);
    return s[s.length >> 1];
  };


  // Iris offset from the eye-corner midpoint, in IMAGE axes, as a fraction of eye width.
  // (Image axes, not eye-corner axes: when the head rolls, the eyeball keeps pointing at
  // the same screen spot, so the image-frame offset stays put. The old eye-axis
  // projection rotated with the head and dragged the bubble.)
  function eyeOffset(lm, e, W, H) {
    const A = lm[e.a],
      B = lm[e.b],
      I = lm[e.iris];
    const ax = A.x * W,
      ay = A.y * H,
      bx = B.x * W,
      by = B.y * H;
    const w = Math.hypot(bx - ax, by - ay) || 1;
    return {
      ox: (I.x * W - (ax + bx) / 2) / w,
      oy: (I.y * H - (ay + by) / 2) / w,
      ear:
        Math.hypot(
          (lm[e.up].x - lm[e.low].x) * W,
          (lm[e.up].y - lm[e.low].y) * H,
        ) / w,
    };
  }

  // 3D head orientation from cheeks  + forehead/chin , plus
  // where the face sits in the frame (cx, cy) and how big it is (scale ~ distance).
  function headFeatures(lm, W, H) {
    const P = (i) => [lm[i].x * W, lm[i].y * H, lm[i].z * W];
    const L = P(234),
      R = P(454),
      T = P(10),
      C = P(152);
    const xAxis = unit(sub(R, L));
    const yRaw = sub(C, T);
    const k = dot3(yRaw, xAxis);
    const yAxis = unit([
      yRaw[0] - k * xAxis[0],
      yRaw[1] - k * xAxis[1],
      yRaw[2] - k * xAxis[2],
    ]);
    const zAxis = cross(xAxis, yAxis);
    return {
      yaw: Math.atan2(zAxis[0], zAxis[2]),
      pitch: Math.atan2(zAxis[1], Math.hypot(zAxis[0], zAxis[2])),
      roll: Math.atan2(xAxis[1], xAxis[0]),
      cx: (L[0] + R[0]) / 2 / W - 0.5,
      cy: (T[1] + C[1]) / 2 / H - 0.5,
      scale: Math.hypot(R[0] - L[0], R[1] - L[1]) / W,
    };
  }

  // Geometric head normalisation (no training needed).
  // Gaze direction = eye-in-head angle + head angle. Turning the head by θ makes the eyes
  // counter-rotate to keep a fixation, shifting the iris by about (eyeball radius / eye width)·θ
  // ≈ 12mm / 30mm ≈ 0.4 eye-widths per radian. Subtracting that gives an iris offset that
  // Rough constant: if the bubble still moves when you turn your head while fixating a dot,
  // raise/lower it (and recalibrate — calibration and exam must use the same value).
  const EYE_PER_RAD = 0.4;

  function extract(lm, W, H) {
    const r = eyeOffset(lm, R_EYE, W, H);
    const l = eyeOffset(lm, L_EYE, W, H);
    const head = headFeatures(lm, W, H);
    return {
      // One unreliable eye should not make an open eye look closed.
      ear: Math.max(r.ear, l.ear),
      ox: (r.ox + l.ox) / 2 - EYE_PER_RAD * head.yaw,
      oy: (r.oy + l.oy) / 2 - EYE_PER_RAD * head.pitch,
      ...head,
    };
  }

  function poseDrift(a, b) {
    const angleDelta = (key) =>
      Math.atan2(Math.sin(a[key] - b[key]), Math.cos(a[key] - b[key]));
    return {
      angle: Math.max(
        Math.abs(angleDelta("yaw")),
        Math.abs(angleDelta("pitch")),
        Math.abs(angleDelta("roll")),
      ),
      center: Math.hypot(a.cx - b.cx, a.cy - b.cy),
      scale: Math.abs(a.scale - b.scale) / Math.max(Math.abs(b.scale), 1e-3),
    };
  }

  function createFaceInputCropper({
    minimumWidth = 0.72,
    faceWidthScale = 2.2,
    followRate = 0.35,
    edgeGuard = 0.05,
    fullFrameEveryMs = 4000,
  } = {}) {
    const canvas = document.createElement("canvas");
    const context = canvas.getContext("2d", { alpha: false });
    if (!context) throw new Error("Could not create the face-crop canvas.");

    let frame = null;
    let roi = null;
    let lastFullAt = 0;

    function prepare(video) {
      const width = video.videoWidth || video.width;
      const height = video.videoHeight || video.height;
      if (!width || !height) return video;

      const now = performance.now();
      if (fullFrameEveryMs && now - lastFullAt > fullFrameEveryMs) roi = null;
      if (!roi || roi.width >= width - 1) {
        roi = { left: 0, width };
        lastFullAt = now;
      }

      const sourceWidth = Math.max(1, Math.min(width, roi.width));
      const left = Math.max(0, Math.min(width - sourceWidth, roi.left));
      const inputWidth = Math.max(1, Math.round(width * minimumWidth));
      const inputHeight = Math.max(
        1,
        Math.round((height * inputWidth) / sourceWidth),
      );
      if (canvas.width !== inputWidth || canvas.height !== inputHeight) {
        canvas.width = inputWidth;
        canvas.height = inputHeight;
      }
      context.drawImage(
        video,
        left,
        0,
        sourceWidth,
        height,
        0,
        0,
        inputWidth,
        inputHeight,
      );
      frame = {
        left,
        width: sourceWidth,
        inputWidth,
        fullWidth: width,
      };
      return canvas;
    }

    function mapResults(results) {
      const faces = results.multiFaceLandmarks;
      if (!frame || !Array.isArray(faces)) return results;

      const mappedFaces = faces.map((landmarks) =>
        landmarks.map((point) => ({
          ...point,
          x: (frame.left + point.x * frame.width) / frame.fullWidth,
          z: point.z * (frame.width / frame.fullWidth),
        })),
      );
      if (mappedFaces.length) {
        let minX = 1;
        let maxX = 0;
        for (const landmarks of mappedFaces) {
          for (const point of landmarks) {
            if (!Number.isFinite(point.x)) continue;
            minX = Math.min(minX, point.x);
            maxX = Math.max(maxX, point.x);
          }
        }

        if (maxX > minX) {
          const cropLeft = frame.left / frame.fullWidth;
          const cropRight = (frame.left + frame.width) / frame.fullWidth;
          if (minX - cropLeft < edgeGuard || cropRight - maxX < edgeGuard) {
            roi = null;
            frame = null;
            return { ...results, multiFaceLandmarks: mappedFaces };
          }

          const faceWidth = maxX - minX;
          const nextWidth = Math.min(
            1,
            Math.max(minimumWidth, faceWidth * faceWidthScale),
          ) * frame.fullWidth;
          const center = (minX + maxX) * 0.5 * frame.fullWidth;
          const nextLeft = Math.max(
            0,
            Math.min(frame.fullWidth - nextWidth, center - nextWidth * 0.5),
          );
          if (!roi || roi.width >= frame.fullWidth - 1) {
            roi = { left: nextLeft, width: nextWidth };
          } else {
            roi = {
              left: roi.left + (nextLeft - roi.left) * followRate,
              width: roi.width + (nextWidth - roi.width) * followRate,
            };
          }
        } else {
          roi = null;
        }
      } else {
        roi = null;
      }

      frame = null;
      return { ...results, multiFaceLandmarks: mappedFaces };
    }

    return { prepare, mapResults };
  }

  // time-based exponential smoothing over all features
  function makeSmoother(tauMs = 250) {
    const s = { init: false, t: 0 };
    const fn = (raw, now) => {
      if (!s.init) {
        KEYS.forEach((k) => (s[k] = raw[k]));
        s.init = true;
        s.t = now;
        return s;
      }
      const a = 1 - Math.exp(-(now - s.t) / tauMs);
      s.t = now;
      KEYS.forEach((k) => (s[k] += (raw[k] - s[k]) * a));
      return s;
    };
    fn.reset = () => {
      s.init = false;
    };
    return fn;
  }

  const nEyeTerms = (quad) => (quad ? 6 : 3);
  function feats(s, quad, rng) {
    const head = HEAD_KEYS.map((k) => s[k]);
    if (!quad) return [1, s.ox, s.oy].concat(head);

    let xx = s.ox * s.ox,
      yy = s.oy * s.oy,
      xy = s.ox * s.oy;
    if (rng) {
      const cx = Math.max(rng.ox[0], Math.min(rng.ox[1], s.ox));
      const cy = Math.max(rng.oy[0], Math.min(rng.oy[1], s.oy));
      const dx = s.ox - cx,
        dy = s.oy - cy;
      xx = cx * cx + 2 * cx * dx;
      yy = cy * cy + 2 * cy * dy;
      xy = cx * cy + cy * dx + cx * dy;
    }
    return [1, s.ox, s.oy, xx, yy, xy].concat(head);
  }

  function solve(A, b) {
    const n = b.length;
    for (let i = 0; i < n; i++) {
      let p = i;
      for (let r = i + 1; r < n; r++)
        if (Math.abs(A[r][i]) > Math.abs(A[p][i])) p = r;
      [A[i], A[p]] = [A[p], A[i]];
      [b[i], b[p]] = [b[p], b[i]];
      for (let r = i + 1; r < n; r++) {
        const f = A[r][i] / A[i][i];
        for (let c = i; c < n; c++) A[r][c] -= f * A[i][c];
        b[r] -= f * b[i];
      }
    }
    const x = Array(n).fill(0);
    for (let i = n - 1; i >= 0; i--) {
      let s = b[i];
      for (let c = i + 1; c < n; c++) s -= A[i][c] * x[c];
      x[i] = s / A[i][i];
    }
    return x;
  }

  function fit(rows, quad) {
    const F = rows.map((r) => feats(r, quad));
    const wts = rows.map((r) => r.w ?? 1); // optional per-row weight
    const k = F[0].length,
      n = wts.reduce((a, b) => a + b, 0),
      nEye = nEyeTerms(quad);
    const mu = Array(k).fill(0),
      sd = Array(k).fill(1);
    for (let j = 1; j < k; j++) {
      mu[j] = F.reduce((s, f, i) => s + wts[i] * f[j], 0) / n;
      sd[j] =
        Math.sqrt(
          F.reduce((s, f, i) => s + wts[i] * (f[j] - mu[j]) ** 2, 0) / n,
        ) || 1;
      if (j >= nEye) sd[j] = Math.max(sd[j], HEAD_SD_FLOOR[j - nEye]);
    }
    const Z = F.map((f) => f.map((v, j) => (j ? (v - mu[j]) / sd[j] : 1)));
    const lambda = (j) => (j === 0 ? 0 : j < nEye ? RIDGE_EYE : RIDGE_HEAD) * n;
    const fitOne = (key) => {
      const A = Array.from({ length: k }, () => Array(k).fill(0));
      const b = Array(k).fill(0);
      Z.forEach((z, i) => {
        const wt = wts[i];
        for (let p = 0; p < k; p++) {
          b[p] += wt * z[p] * rows[i][key];
          for (let q = 0; q < k; q++) A[p][q] += wt * z[p] * z[q];
        }
      });
      for (let p = 1; p < k; p++) A[p][p] += lambda(p);
      return solve(A, b);
    };
    const rngOf = (key) => {
      const values = rows.map((r) => r[key]).filter(Number.isFinite);
      return values.length
        ? [Math.min(...values), Math.max(...values)]
        : [0, 0];
    };
    return {
      quad,
      mu,
      sd,
      wx: fitOne("sx"),
      wy: fitOne("sy"),
      rng: { ox: rngOf("ox"), oy: rngOf("oy") },
    };
  }

  function predict(m, s, headGain = 1) {
    const predictAxis = (axisModel, weights) => {
      const nEye = nEyeTerms(axisModel.quad);
      const z = feats(s, axisModel.quad, axisModel.rng).map((v, j) => {
        if (!j) return 1;
        const t = (v - axisModel.mu[j]) / axisModel.sd[j];
        if (j < nEye) return t;
        const key = HEAD_KEYS[j - nEye];
        const gain =
          typeof headGain === "number" ? headGain : (headGain[key] ?? 0);
        return Math.max(-HEAD_CLAMP, Math.min(HEAD_CLAMP, t)) * gain;
      });
      return z.reduce((sum, v, j) => sum + v * weights[j], 0);
    };
    const yModel = m.yModel || m;
    return {
      x: predictAxis(m, m.wx),
      y: predictAxis(yModel, yModel.wy),
    };
  }

  const pxErr = (r, m) => {
    const p = predict(m, r);
    return Math.hypot((p.x - r.sx) * innerWidth, (p.y - r.sy) * innerHeight);
  };
  const trainErr = (rows, m) =>
    rows.reduce((s, r) => s + pxErr(r, m), 0) / rows.length;

  // leave-one-screen-position-out (still + head-move samples of a position leave together)
  function looErr(rows, quad) {
    let sum = 0,
      n = 0;
    for (const s of new Set(rows.map((r) => r.spot))) {
      const m = fit(
        rows.filter((r) => r.spot !== s),
        quad,
      );
      const test = rows.filter((r) => r.spot === s);
      const preds = test.map((r) => predict(m, r));
      const x = med(preds.map((p) => p.x)),
        y = med(preds.map((p) => p.y));
      sum += Math.hypot(
        (x - test[0].sx) * innerWidth,
        (y - test[0].sy) * innerHeight,
      );
      n++;
    }
    return sum / n;
  }

  function loadCalibration() {
    try {
      const d = JSON.parse(localStorage.getItem("gazeCalibrationData"));
      return d && d.version === VERSION && d.geometryOk === true ? d : null;
    } catch (_) {
      return null;
    }
  }

  //online learning from clicks
  const range = (a) => Math.max(...a) - Math.min(...a);
  const snapshot = (f) => {
    const o = {};
    KEYS.forEach((k) => (o[k] = f[k]));
    return o;
  };

  // Every real click on an answer / Next button is a labeled sample: the student was looking
  // at the click position just before pressing. We keep the last 2s of smoothed features,
  // take the stable fixation window just before the click, and refit with the calibration rows.
  // Returns null if the saved calibration has no rows (old calibration).
  function createOnline(calData, opts = {}) {
    if (!calData || !Array.isArray(calData.rows) || !calData.rows.length)
      return null;
    const o = {
      winFromMs: 600, // use frames from 600ms ... 150ms before the click
      winToMs: 150,
      minFrames: 4,
      maxSpreadPx: 150, // fixation must be stable (model-predicted spread)
      gatePx: Math.max(350, 3 * (calData.accuracy || 0)), // reject clicks far from what the model sees
      clickWeight: 4, // a clean averaged click ≈ 4 raw calibration frames
      gateWeight: 8,
      maxClicks: 40, // keep the most recent N
      maxGate: 5,
      minClicks: 3,
      refitEvery: 3,
      xOnly: false,
      ...opts,
    };
    const quad = calData.best !== "lin";
    let model = quad ? calData.modelQuad : calData.modelLin;
    if (!model) return null;
    const calibrationModel = model;
    const featureKeys = [...KEYS, ...HEAD_KEYS];
    const baseRows = calData.rows
      .filter(
        (r) =>
          r &&
          featureKeys.every((k) => Number.isFinite(r[k])) &&
          Number.isFinite(r.sx) &&
          Number.isFinite(r.sy),
      );
    const base = baseRows.map((r) => ({ ...r, w: 90 / baseRows.length })); // Keep total calibration weight at 90 as row counts vary.
    if (!base.length) return null;
    const baseTrain = trainErr(base, model);
    let clicks = [];
    let accepted = 0;
    let lastSample = null;
    const buf = [];

    const keepLatest = (items, limit) =>
      limit > 0 ? items.slice(-limit) : [];
    const trim = (arr) => {
      const keep = new Set([
        ...keepLatest(arr.filter((row) => row.gate), o.maxGate),
        ...keepLatest(arr.filter((row) => !row.gate), o.maxClicks),
      ]);
      return arr.filter((row) => keep.has(row));
    };

    function push(f, now) {
      buf.push({ t: now, f: snapshot(f) });
      while (buf.length && now - buf[0].t > 2000) buf.shift();
    }

    function refit(nextClicks = clicks) {
      const m = fit([...base, ...nextClicks], quad);
      if (o.xOnly) {
        m.yModel = {
          quad: calibrationModel.quad,
          mu: calibrationModel.mu,
          sd: calibrationModel.sd,
          wy: calibrationModel.wy,
          rng: calibrationModel.rng,
        };
      }
      // safety: the new model must still explain the calibration dots reasonably
      if (trainErr(base, m) > 1.6 * baseTrain + 40) return false;
      model = m;
      return true;
    }

    function addClick(x, y, now, forceRefit = false, kind = "click") {
      lastSample = null;
      if (
        !Number.isFinite(x) ||
        !Number.isFinite(y) ||
        !Number.isFinite(now) ||
        innerWidth <= 0 ||
        innerHeight <= 0 ||
        x < 0 ||
        x > innerWidth ||
        y < 0 ||
        y > innerHeight
      )
        return "invalid-click";
      const frames = buf.filter(
        (b) => now - b.t >= o.winToMs && now - b.t <= o.winFromMs,
      );
      if (frames.length < o.minFrames) return "too-few-frames";
      const preds = frames.map((b) => predict(model, b.f));
      const px = preds.map((p) => p.x * innerWidth);
      const py = preds.map((p) => p.y * innerHeight);
      if (range(px) > o.maxSpreadPx || range(py) > o.maxSpreadPx)
        return "unstable";
      if (
        kind !== "gate" &&
        (o.xOnly
          ? Math.abs(med(px) - x) > o.gatePx
          : Math.hypot(med(px) - x, med(py) - y) > o.gatePx)
      )
        return "outlier";
      const feat = {};
      KEYS.forEach((k) => (feat[k] = med(frames.map((b) => b.f[k]))));
      HEAD_KEYS.forEach((k) => (feat[k] = med(frames.map((b) => b.f[k]))));
      const predictedY = predict(calibrationModel, feat).y;
      lastSample = {
        ...feat,
        sx: x / innerWidth,
        sy: o.xOnly ? predictedY : y / innerHeight,
        spot: -1,
        ...(kind === "gate" ? { gate: true } : {}),
        w: kind === "gate" ? o.gateWeight : o.clickWeight,
      };
      const nextClicks = [
        ...clicks,
        lastSample,
      ];
      const trimmedClicks = trim(nextClicks);
      const nextAccepted = accepted + 1;
      if (
        (forceRefit ||
          (nextAccepted >= o.minClicks &&
            nextAccepted % o.refitEvery === 0)) &&
        !refit(trimmedClicks)
      )
        return "refit-rejected";
      clicks = trimmedClicks;
      accepted = nextAccepted;
      return "ok";
    }

    return {
      push,
      addClick,
      getModel: () => model,
      getLastSample: () => lastSample,
      exportClicks: () => clicks,
      importClicks: (arr, forceRefit = false) => {
        const safeClicks = Array.isArray(arr)
          ? arr
              .filter(
                (r) =>
                  r &&
                  featureKeys.every((k) => Number.isFinite(r[k])) &&
                  Number.isFinite(r.sx) &&
                  Number.isFinite(r.sy) &&
                  r.sx >= 0 &&
                  r.sx <= 1 &&
                  r.sy >= 0 &&
                  r.sy <= 1,
              )
              .map((r) => {
                const isGate =
                  r.gate === true ||
                  r.source === "recording-icon-gate" ||
                  r.source === "recording-icon-position-sweep";
                return {
                  ...snapshot(r),
                  sx: r.sx,
                  sy:
                    o.xOnly && !isGate
                      ? predict(calibrationModel, r).y
                      : r.sy,
                  spot: -1,
                  w: isGate ? o.gateWeight : o.clickWeight,
                  ...(isGate ? { gate: true } : {}),
                };
              })
          : [];
        const trimmedClicks = trim(safeClicks);
        if (
          trimmedClicks.length >= o.minClicks ||
          (forceRefit && trimmedClicks.length > 0)
        ) {
          if (!refit(trimmedClicks)) {
            clicks = [];
            accepted = 0;
            return 0;
          }
        }
        clicks = trimmedClicks;
        accepted = clicks.length;
        return clicks.length;
      },
      setXOnly: (value) => {
        const previous = o.xOnly;
        o.xOnly = !!value;
        if (o.xOnly === previous || refit(clicks)) return true;
        o.xOnly = previous;
        return false;
      },
    };
  }

  return {
    VERSION,
    extract,
    poseDrift,
    createFaceInputCropper,
    makeSmoother,
    fit,
    predict,
    trainErr,
    looErr,
    loadCalibration,
    med,
    createOnline,
  };
})();
