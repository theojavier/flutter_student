// Loaded by exam.html after gaze-core.js and yolo-eye.js. Trusted, stable exam clicks provide
// additional gaze labels and are kept only for the current exam session.
//
// Camera / face protection added here:
//   1. Face lost for FACE_LOST_MS             - strike
//   2. Camera stalled / ended / muted         - strike (watchdog + track events)
//   3. Eyes closed / low EAR for BLINK_MAX_MS - treated as looking away (no more free pass)
//   4. More than one face in frame            - strike

// FaceMesh drawing utilities
function drawFaceMesh(ctx, landmarks, width, height) {
  const connections = window.FACEMESH_TESSELATION;
  if (!Array.isArray(connections)) {
    throw new Error("MediaPipe FaceMesh tessellation is unavailable.");
  }
  ctx.strokeStyle = "#72e0a7";
  ctx.lineWidth = Math.max(0.5, width / 3200);
  ctx.beginPath();
  for (const [start, end] of connections) {
    const startPoint = landmarks[start];
    const endPoint = landmarks[end];

    if (startPoint && endPoint) {
      ctx.moveTo(startPoint.x * width, startPoint.y * height);
      ctx.lineTo(endPoint.x * width, endPoint.y * height);
    }
  }
  ctx.stroke();
}

const BLINK_EAR = 0.11; // Match YoloEye.cfg.blinkEar to prevent freeze-then-jump
const MOBILE_FILTER = window.__examIsMobilePlatform === true;
const AWAY_MS = MOBILE_FILTER ? 5000 : 3000;
const HEAD_LIMIT_RAD = 0.7; 

const BLINK_MAX_MS = 1500; 
const BLINK_REL = 0.70;
const BLINK_WIN_MS = 1500;
const BLINK_SETTLE_MS = 120;
const BLINK_VEL = 1.5;
const BLINK_VEL_MIN_EAR_RATIO = 0.9;
const BLINK_WARM_FRAMES = 1;
let blinkWarmFrames = 0;
let blinkHoldGeneration = 0;
let blinkHoldActive = false;
window.gazeBlinkHolding = false;
const FACE_LOST_MS = 1500; // tolerate brief tracking drops before striking
const FACE_LOSS_SUBMIT_MS = 5000;
const MULTI_FACE_MS = 1500; // second face must persist this long before a strike
const PRE_GATE_MISSING_VISION_GRACE_MS = 5000;
const CAMERA_STALL_MS = 3000; // no FaceMesh results for this long = camera stopped/blocked
const STALL_STRIKE_INTERVAL_MS = 5000; // at most one camera-loss strike per interval
const WATCHDOG_INTERVAL_MS = 1000;
let preGateFaceMissingSince = 0;
let preGateEyesMissingSince = 0;
let preGateFaceStrikeIssued = false;
let preGateEyesStrikeIssued = false;
window.examVisionModelsReady = false;


const FACE_MIN_CONF = 0.55; // MediaPipe only return

faceMesh.setOptions({
  maxNumFaces: 2,
  refineLandmarks: true,
  minDetectionConfidence: FACE_MIN_CONF,
  minTrackingConfidence: FACE_MIN_CONF,
});

const calData = GazeCore.loadCalibration(); // null if missing or from an older version
const featureRange = (key) => {
  const values = (calData?.rows || [])
    .map((row) => row[key])
    .filter(Number.isFinite);
  return values.length ? [Math.min(...values), Math.max(...values)] : null;
};
const eyeRange = { ox: featureRange("ox"), oy: featureRange("oy") };
const OUT_MARGIN = 0.5;
const limitToCalibratedRange = (value, range) => {
  if (!range) return value;
  const margin = (range[1] - range[0]) * OUT_MARGIN;
  return Math.max(range[0] - margin, Math.min(range[1] + margin, value));
};
const outsideCalibratedRange = (value, range) => {
  if (!range) return false;
  const margin = (range[1] - range[0]) * OUT_MARGIN;
  return value < range[0] - margin || value > range[1] + margin;
};
if (calData) {
  for (const savedModel of [calData.modelLin, calData.modelQuad]) {
    if (savedModel && !savedModel.rng && eyeRange.ox && eyeRange.oy)
      savedModel.rng = eyeRange;
  }
}
let model = calData ? (calData.best === "lin" ? calData.modelLin : calData.modelQuad) : null;
const baseModel = model;
let headBase = calData?.headBase || { yaw: 0, pitch: 0, roll: 0 };
try {
  const savedHeadBase = JSON.parse(
    sessionStorage.getItem("gazeGateHeadBase") || "null",
  );
  if (
    savedHeadBase &&
    ["yaw", "pitch", "roll"].every((key) =>
      Number.isFinite(savedHeadBase[key]),
    )
  ) {
    headBase = savedHeadBase;
  }
} catch (error) {
  console.warn("Could not restore the exam's live head-pose baseline:", error);
}


YoloEye.applyCfg(calData?.yoloCfg);


YoloEye.cfg.minCut = 0.8;       // lower cutoff adds steadiness while the eyes are still
YoloEye.cfg.beta = 4;            // was 6 - less aggressive opening on movement
YoloEye.cfg.boxSmoothing = 0.6;  // was 0.85 - eye crop follows movement faster
YoloEye.cfg.blinkEar = 0.11;     // was 0.14 - fixes bottom gaze (looking down drops EAR)
YoloEye.cfg.disagree = 0.2;      // was 0.10 - average both eyes more often (less switching)


const examSmoothTauMs = Math.max(
  Number.isFinite(calData?.smoothTauMs) ? calData.smoothTauMs : 250,
  450,
);
const smoothGaze = YoloEye.makeSmoother(examSmoothTauMs, 3);
const yoloReady = () => (typeof YoloEye.isReady === "function" ? YoloEye.isReady() : !!YoloEye.ready);
let yoloBusy = false; // the YOLO step is slower than a camera frame: don't let frames pile up

const HEAD_GAIN = 0.05;      
const GAZE_BIAS_X = -0.03;
const R_MIN = 28;              // px: bubble radius when the model is calm
const R_BASE_MAX = 60;         // px: cap calibration-derived radius so a good calibration can look smaller
const R_MAX = 120;             // px: bubble radius when it is very unsure
const SPREAD_WIN_MS = 700;     // window used to measure how much the raw estimate is jumping around
const SPREAD_FULL_PX = 140;    // 80%-cloud radius (px) at which the bubble/rule are most forgiving
const SPREAD_MIN_N = 5;
const CLOUD_PCT = 0.8;
const HEAD_R_GAIN = 120;       // px of extra radius per radian of head turn (looks only, never loosens the rule)
// const AWAY_DECAY = 0.7;     // Previous behavior: good gaze reduced away time gradually.
const HEAD_EYE_FALLBACK_MIN_RAD = 0.15; // use eyes alone if head motion pushes the estimate outside the exam area
 
const clampPx = (v, a, b) => Math.max(a, Math.min(b, v));
const pxA = (cut, dt) => 1 / (1 + 1 / (2 * Math.PI * cut) / dt);
class PxFilter {
  constructor(minCut = 0.4, beta = 0.004, dCut = 1) {
    Object.assign(this, { minCut, beta, dCut, x: null, dx: 0, t: 0 });
  }
  reset() { this.x = null; }
  filter(v, tMs) {
    if (this.x === null || tMs - this.t > 1000) { this.x = v; this.dx = 0; this.t = tMs; return v; }
    const dt = Math.max((tMs - this.t) / 1000, 1e-3);
    this.t = tMs;
    this.dx += pxA(this.dCut, dt) * ((v - this.x) / dt - this.dx);
    this.x += pxA(this.minCut + this.beta * Math.abs(this.dx), dt) * (v - this.x);
    return this.x;
  }
}
const posX = MOBILE_FILTER
  ? new PxFilter(0.14, 0.0005)
  : new PxFilter();
const posY = MOBILE_FILTER
  ? new PxFilter(0.1, 0.00025)
  : new PxFilter();
const posHist = []; // raw (unfiltered) screen estimates of the last SPREAD_WIN_MS
let usingEyeFirstFallbackX = false;
let usingEyeFirstFallbackY = false;
const FALLBACK_FADE_MS = 500;
let fallbackBlendX = 0;
let fallbackBlendY = 0;
let lastFallbackBlendAt = performance.now();
const IRIS_LOCK_FRAC = 0.05;
const IRIS_UNLOCK_FRAC = 0.06;
const IRIS_WIN_MS = 400;
const IRIS_HEAD_MAX_RAD = 0.5;
const irisHistory = [];
let irisLock = null;
const jitterSamples = [];
let lastJitterLogAt = 0;
const earHist = [];
let lastBlinkishAt = -1e9;
let lastGazeT = performance.now();
let awayMs = 0;       // leaky "time spent outside": jitter in and out cancels, real looking away builds up
const Y_BLIP_PX = 140;       // was 90
const Y_CONFIRM_FRAMES = 2;
const Y_STILL_WINDOW_MS = 700;
const Y_STILL_MIN_MS = 500;
const Y_STILL_RANGE_PX = 36;
const Y_STILL_UNLOCK_PX = 48;
const Y_STILL_CONFIRM_FRAMES = 3;
let yStable = null;
let yCandidate = null;
let yCandidateCount = 0;
let yCandidateDirection = 0;
const yStillSamples = [];
let yStillAnchor = null;
let yStillCandidateCount = 0;

function filterYBlips(y) {
  if (!Number.isFinite(y)) return y;
  if (yStable === null) {
    yStable = y;
    return y;
  }

  if (Math.abs(y - yStable) <= Y_BLIP_PX) {
    yStable = y;
    yCandidate = null;
    yCandidateCount = 0;
    yCandidateDirection = 0;
    return yStable;
  }

  const direction = Math.sign(y - yStable);
  if (yCandidate === null || direction !== yCandidateDirection) {
    yCandidate = y;
    yCandidateCount = 1;
    yCandidateDirection = direction;
    return yStable;
  }

  yCandidate = y;
  yCandidateCount++;
  if (yCandidateCount >= Y_CONFIRM_FRAMES) {
    yStable = y;
    yCandidate = null;
    yCandidateCount = 0;
    yCandidateDirection = 0;
  }
  return yStable;
}

function resetYBlipFilter() {
  yStable = null;
  yCandidate = null;
  yCandidateCount = 0;
  yCandidateDirection = 0;
  yStillSamples.length = 0;
  yStillAnchor = null;
  yStillCandidateCount = 0;
}

function stabilizeY(now, y, rect) {
  if (!Number.isFinite(y)) return y;

  if (yStillAnchor !== null) {
    const anchorInsideCard =
      yStillAnchor >= rect.top && yStillAnchor <= rect.bottom;
    const gazeOutsideCard = y < rect.top || y > rect.bottom;
    if (MOBILE_FILTER && anchorInsideCard && gazeOutsideCard) {
      yStillAnchor = null;
      yStillCandidateCount = 0;
      yStillSamples.length = 0;
      return y;
    }

    if (Math.abs(y - yStillAnchor) <= Y_STILL_UNLOCK_PX) {
      yStillCandidateCount = 0;
      return yStillAnchor;
    }

    yStillCandidateCount++;
    if (yStillCandidateCount < Y_STILL_CONFIRM_FRAMES) return yStillAnchor;
    yStillAnchor = null;
    yStillCandidateCount = 0;
    yStillSamples.length = 0;
    return y;
  }

  yStillSamples.push({ t: now, y });
  while (yStillSamples.length && now - yStillSamples[0].t > Y_STILL_WINDOW_MS)
    yStillSamples.shift();

  if (
    yStillSamples.length >= 5 &&
    now - yStillSamples[0].t >= Y_STILL_MIN_MS
  ) {
    const values = yStillSamples.map((sample) => sample.y);
    if (Math.max(...values) - Math.min(...values) <= Y_STILL_RANGE_PX) {
      yStillAnchor = GazeCore.med(values);
      yStillCandidateCount = 0;
      return yStillAnchor;
    }
  }
  return y;
}

const biasX = GAZE_BIAS_X * window.innerWidth;
const biasY = 0;

const GATE_SKIP_MS = 200;
const GATE_MIN_FRAMES = 5;
const GATE_MAX_SPREAD = 120;
const GATE_MAX_FRAME_GAP_MS = 750;
const GATE_STAGE_MS = 1000;
const GATE_STAGES = [
  {
    name: "center",
    instruction:
      "Keep your face centered and facing forward; look at the recording icon.",
  },
  {
    name: "left",
    instruction:
      "Shift your face slightly left in the camera view without turning; keep looking at the icon.",
    axis: "cx",
  },
  {
    name: "right",
    instruction:
      "Shift your face slightly right in the camera view without turning; keep looking at the icon.",
    axis: "cx",
  },
  {
    name: "up",
    instruction:
      "Shift your face slightly up in the camera view without tilting; keep looking at the icon.",
    axis: "cy",
  },
  {
    name: "down",
    instruction:
      "Shift your face slightly down in the camera view without tilting; keep looking at the icon.",
    axis: "cy",
  },
];
const GATE_CAPTURE_MS = GATE_STAGE_MS * GATE_STAGES.length;
window.examGazeGateConfig = {
  durationMs: GATE_CAPTURE_MS,
  stageMs: GATE_STAGE_MS,
  instructions: GATE_STAGES.map((stage) => stage.instruction),
};
const gateFrames = [];
let gateLearned = !!window.examStarted;
let gateCaptureStartedAt = null;

function gateTarget() {
  const now = performance.now();
  if (cachedGateTarget && now - cachedGateTargetAt < 200) {
    return cachedGateTarget;
  }
  const el =
    document.querySelector("#examContentGate .record-icon--gate") ||
    document.getElementById("examGate");
  if (!el) {
    cachedGateTarget = null;
    return null;
  }
  const rect = el.getBoundingClientRect();
  if (rect.width < 1 || rect.height < 1) {
    cachedGateTarget = null;
    return null;
  }
  cachedGateTarget = {
    x: rect.left + rect.width / 2,
    y: rect.top + rect.height / 2,
  };
  cachedGateTargetAt = now;
  return cachedGateTarget;
}

let cachedGateTarget = null;
let cachedGateTargetAt = 0;

window.beginExamGateLearning = () => {
  gateFrames.length = 0;
  gateCaptureStartedAt = performance.now();
  gateLearned = false;
};

window.resetExamGateLearning = () => {
  gateFrames.length = 0;
  gateCaptureStartedAt = null;
};

function gateRecord(now, x, y, target, features) {
  gateFrames.push({
    t: now,
    x,
    y,
    tx: target.x,
    ty: target.y,
    features: {
      ox: features.ox,
      oy: features.oy,
      yaw: features.yaw,
      pitch: features.pitch,
      roll: features.roll,
      cx: features.cx,
      cy: features.cy,
      scale: features.scale,
    },
  });
  while (gateFrames.length && now - gateFrames[0].t > GATE_CAPTURE_MS + 1000)
    gateFrames.shift();
}

function summarizeGateStage(stage, stageIndex, captureStartedAt) {
  const stageStart = captureStartedAt + stageIndex * GATE_STAGE_MS;
  const frames = gateFrames.filter(
    (frame) =>
      frame.t >= stageStart + GATE_SKIP_MS &&
      frame.t < stageStart + GATE_STAGE_MS,
  );
  if (frames.length < GATE_MIN_FRAMES) {
    return {
      reason: `${stage.name}: too few frames (${frames.length}/${GATE_MIN_FRAMES})`,
      sample: null,
    };
  }

  const median = GazeCore.med;
  const featureKeys = ["ox", "oy", "yaw", "pitch", "roll", "cx", "cy", "scale"];
  const pose = Object.fromEntries(
    featureKeys.map((key) => [
      key,
      median(frames.map((frame) => frame.features[key])),
    ]),
  );
  const stablePoseFrames = frames.filter((frame) => {
    const drift = GazeCore.poseDrift(frame.features, pose);
    return drift.angle <= 0.14 && drift.center <= 0.035 && drift.scale <= 0.12;
  });
  if (stablePoseFrames.length < GATE_MIN_FRAMES) {
    return {
      reason: `${stage.name}: face position or pose was not steady`,
      sample: null,
    };
  }

  const mx = median(stablePoseFrames.map((frame) => frame.x));
  const my = median(stablePoseFrames.map((frame) => frame.y));
  const stableInliers = stablePoseFrames.filter(
    (frame) => Math.hypot(frame.x - mx, frame.y - my) <= GATE_MAX_SPREAD,
  );
  if (stableInliers.length < GATE_MIN_FRAMES) {
    return { reason: `${stage.name}: gaze was not steady`, sample: null };
  }

  const tx = median(stableInliers.map((frame) => frame.tx));
  const ty = median(stableInliers.map((frame) => frame.ty));
  const sample = Object.fromEntries(
    featureKeys.map((key) => [
      key,
      median(stableInliers.map((frame) => frame.features[key])),
    ]),
  );
  Object.assign(sample, {
    sx: tx / window.innerWidth,
    sy: ty / window.innerHeight,
    spot: -1,
    gate: true,
    w: 6,
  });
  if (
    !featureKeys.every((key) => Number.isFinite(sample[key])) ||
    !Number.isFinite(sample.sx) ||
    !Number.isFinite(sample.sy) ||
    sample.sx < 0 ||
    sample.sx > 1 ||
    sample.sy < 0 ||
    sample.sy > 1
  ) {
    return { reason: `${stage.name}: invalid features or target`, sample: null };
  }
  return { reason: null, sample };
}

async function learnFromGate(now) {
  const captureStartedAt = gateCaptureStartedAt;
  if (captureStartedAt === null || now - captureStartedAt < GATE_CAPTURE_MS) {
    gateFrames.length = 0;
    gateCaptureStartedAt = null;
    gateLearned = true;
    console.warn(
      "Position calibration skipped: the complete camera-position sweep did not finish.",
    );
    return "gate-not-completed";
  }
  gateCaptureStartedAt = null;
  gateLearned = true;
  if (!gateFrames.length) {
    console.warn("Position calibration skipped: no gate frames were recorded.");
    return "no-gate-frames";
  }

  const firstFrameAt = gateFrames[0].t;
  const lastFrameAt = gateFrames[gateFrames.length - 1].t;
  const hasContinuousCoverage =
    firstFrameAt - captureStartedAt <= 1000 &&
    now - lastFrameAt <= 700 &&
    gateFrames.every(
      (frame, index) =>
        index === 0 ||
        frame.t - gateFrames[index - 1].t <= GATE_MAX_FRAME_GAP_MS,
    );
  if (!hasContinuousCoverage) {
    gateFrames.length = 0;
    console.warn(
      "Position calibration skipped: gaze tracking did not cover the complete sweep.",
    );
    return "incomplete-gate-coverage";
  }

  const stageResults = GATE_STAGES.map((stage, index) =>
    summarizeGateStage(stage, index, captureStartedAt),
  );
  const centerSample = stageResults[0].sample;
  if (!centerSample) {
    gateFrames.length = 0;
    console.warn(
      "Position calibration skipped: no stable centered-face sample.",
      { reason: stageResults[0].reason },
    );
    return "no-center-sample";
  }

  const positionSamples = [centerSample];
  for (let index = 1; index < stageResults.length; index++) {
    const { sample, reason } = stageResults[index];
    const stage = GATE_STAGES[index];
    if (!sample) {
      console.warn("Position calibration stage skipped:", reason);
      continue;
    }

    const positionDelta = Math.abs(sample[stage.axis] - centerSample[stage.axis]);
    const poseDrift = GazeCore.poseDrift(sample, centerSample);
    if (
      positionDelta < 0.025 ||
      positionDelta > 0.25 ||
      poseDrift.angle > 0.25 ||
      poseDrift.scale > 0.2
    ) {
      console.warn(
        `Position calibration stage skipped: ${stage.name} movement was not a steady face translation.`,
        { positionDelta, angle: poseDrift.angle, scale: poseDrift.scale },
      );
      continue;
    }
    positionSamples.push(sample);
  }

  headBase = {
    yaw: centerSample.yaw,
    pitch: centerSample.pitch,
    roll: centerSample.roll,
  };
  try {
    sessionStorage.setItem("gazeGateHeadBase", JSON.stringify(headBase));
  } catch (error) {
    console.warn("Could not save the exam's live head-pose baseline:", error);
  }

  if (online) {
    const previousClicks = online.exportClicks();
    const imported = online.importClicks(
      [...previousClicks, ...positionSamples],
      true,
    );
    if (imported > 0) {
      applyHeadPositionCalibration(online.exportClicks());
      model = online.getModel();
      try {
        sessionStorage.setItem(
          "gazeOnlineClicks",
          JSON.stringify(online.exportClicks()),
        );
      } catch (error) {
        console.warn("Could not save this exam's live gaze calibration:", error);
      }
      console.log(
        "Applied recording-icon face-position samples to the current exam model.",
        { samples: positionSamples.length },
      );
    } else {
      console.warn(
        "Current-exam gaze refit rejected the face-position samples; retaining the saved model.",
      );
      if (previousClicks.length) {
        const restored = online.importClicks(previousClicks, true);
        if (!restored) {
          console.error(
            "Could not restore the previous online gaze samples after a rejected gate refit.",
          );
        }
      }
    }
  }

  gateFrames.length = 0;
  const saved = await saveGazeLearningSample(
    positionSamples,
    "recording-icon-position-sweep",
  );
  return saved
    ? online
      ? `${positionSamples.length} position samples applied to this exam and saved for the next exam`
      : `${positionSamples.length} position samples saved for the next exam`
    : online
      ? "position samples applied to this exam; cloud save failed"
      : "cloud-save-failed";
}

window.learnFromRecordingIconGate = () => learnFromGate(performance.now());
 
function recordSpread(now, x, y) {
  posHist.push({ t: now, x, y });
  while (posHist.length && now - posHist[0].t > SPREAD_WIN_MS) posHist.shift();
  const n = posHist.length;
  if (n < SPREAD_MIN_N) return 0;
  const mx = GazeCore.med(posHist.map((q) => q.x));
  const my = GazeCore.med(posHist.map((q) => q.y));
  const distances = posHist
    .map((q) => Math.hypot(q.x - mx, q.y - my))
    .sort((a, b) => a - b);
  return distances[Math.ceil(CLOUD_PCT * n) - 1];
}

const EXIT_WIN = 4;
const EXIT_VOTES = 3;
const EXIT_MIN_MS = MOBILE_FILTER ? 600 : 300;
const JUMP_PX = 220;
const JUMP_EXTRA_MS = MOBILE_FILTER ? 500 : 250;
const EXIT_INSET = MOBILE_FILTER ? 12 : 3;
let exitOutSince = 0;
let exitOpen = false;
let exitNeedMs = EXIT_MIN_MS;
let lastInsideX = null;
let lastInsideY = null;

function exitReset() {
  exitOutSince = 0;
  exitOpen = false;
  exitNeedMs = EXIT_MIN_MS;
  lastInsideX = null;
  lastInsideY = null;
}

function exitGate(rect, now, x, y) {
  const inside = (px, py) =>
    px >= rect.left &&
    px <= rect.right &&
    py >= rect.top &&
    py <= rect.bottom;

  if (inside(x, y)) {
    exitOutSince = 0;
    exitOpen = false;
    lastInsideX = x;
    lastInsideY = y;
    return { x, y };
  }

  if (!exitOpen) {
    if (!exitOutSince) {
      exitOutSince = now;
      const raw = posHist[posHist.length - 1];
      const jump =
        raw && lastInsideX !== null
          ? Math.hypot(raw.x - lastInsideX, raw.y - lastInsideY)
          : 0;
      exitNeedMs = EXIT_MIN_MS + (jump > JUMP_PX ? JUMP_EXTRA_MS : 0);
    }

    const outsideVotes = posHist
      .slice(-EXIT_WIN)
      .filter((point) => !inside(point.x, point.y)).length;
    if (
      now - exitOutSince >= exitNeedMs &&
      (MOBILE_FILTER || outsideVotes >= EXIT_VOTES)
    ) {
      exitOpen = true;
    }
  }

  if (exitOpen) return { x, y };
  return {
    x: clampPx(x, rect.left + EXIT_INSET, rect.right - EXIT_INSET),
    y: clampPx(y, rect.top + EXIT_INSET, rect.bottom - EXIT_INSET),
  };
}

function blinkGuard(now, ear) {
  const previous = earHist[earHist.length - 1];
  earHist.push({ t: now, e: ear });
  while (earHist.length && now - earHist[0].t > BLINK_WIN_MS) earHist.shift();
  const openEar = Math.max(...earHist.map((q) => q.e));
  const earVelocity =
    previous
      ? Math.abs(ear - previous.e) /
        Math.max((now - previous.t) / 1000, 0.01)
      : 0;
  const lidMoving =
    earVelocity > BLINK_VEL &&
    Math.min(ear, previous?.e ?? ear) < openEar * BLINK_VEL_MIN_EAR_RATIO;
  const blinkish =
    lidMoving || ear < Math.max(BLINK_EAR, openEar * BLINK_REL);
  if (blinkish) lastBlinkishAt = now;
  return blinkish || now - lastBlinkishAt < BLINK_SETTLE_MS;
}

function resetIrisHold() {
  irisHistory.length = 0;
  irisLock = null;
  window.gazeIrisBubbleLocked = false;
}

function holdBubbleWhileIrisStill(now, features, headDev, x, y) {
  const spanX = eyeRange.ox
    ? Math.max(eyeRange.ox[1] - eyeRange.ox[0], 0.05)
    : 0.3;
  const spanY = eyeRange.oy
    ? Math.max(eyeRange.oy[1] - eyeRange.oy[0], 0.05)
    : 0.3;

  if (
    headDev > IRIS_HEAD_MAX_RAD ||
    outsideCalibratedRange(features.ox, eyeRange.ox) ||
    outsideCalibratedRange(features.oy, eyeRange.oy)
  ) {
    resetIrisHold();
    return { x, y };
  }

  if (irisLock) {
    const movement = Math.max(
      Math.abs(features.ox - irisLock.ox) / spanX,
      Math.abs(features.oy - irisLock.oy) / spanY,
    );
    if (movement <= IRIS_UNLOCK_FRAC) {
      window.gazeIrisBubbleLocked = true;
      return { x: irisLock.x, y: irisLock.y };
    }
    resetIrisHold();
  }

  irisHistory.push({ t: now, ox: features.ox, oy: features.oy });
  while (irisHistory.length && now - irisHistory[0].t > IRIS_WIN_MS)
    irisHistory.shift();

  if (
    irisHistory.length >= 6 &&
    now - irisHistory[0].t >= IRIS_WIN_MS * 0.8
  ) {
    const xs = irisHistory.map((sample) => sample.ox);
    const ys = irisHistory.map((sample) => sample.oy);
    const movement = Math.max(
      (Math.max(...xs) - Math.min(...xs)) / spanX,
      (Math.max(...ys) - Math.min(...ys)) / spanY,
    );
    if (movement < IRIS_LOCK_FRAC) {
      irisLock = {
        ox: GazeCore.med(xs),
        oy: GazeCore.med(ys),
        x,
        y,
      };
      window.gazeIrisBubbleLocked = true;
      return { x, y };
    }
  }

  window.gazeIrisBubbleLocked = false;
  return { x, y };
}

function setBlinkHold(hold) {
  if (hold && !blinkHoldActive) blinkHoldGeneration++;
  if (hold && !blinkHoldActive) resetIrisHold();
  if (!hold && blinkHoldActive) {
    targetX = bubbleX;
    targetY = bubbleY;
    smoothGaze.reset();
    blinkWarmFrames = BLINK_WARM_FRAMES;
    lastGazeT = performance.now();
  }
  blinkHoldActive = hold;
  window.gazeBlinkHolding = hold;
}

function resetBlinkGuard() {
  earHist.length = 0;
  lastBlinkishAt = -1e9;
}

function visibleRect(rect) {
  const zone = document.getElementById("examZone")?.getBoundingClientRect();
  const left = Math.max(rect.left, 0, zone ? zone.left : 0);
  const top = Math.max(rect.top, 0, zone ? zone.top : 0);
  const right = Math.min(
    rect.right,
    window.innerWidth,
    zone ? zone.right : Infinity,
  );
  const bottom = Math.min(
    rect.bottom,
    window.innerHeight,
    zone ? zone.bottom : Infinity,
  );
  return {
    left,
    top,
    right,
    bottom,
    width: Math.max(0, right - left),
    height: Math.max(0, bottom - top),
  };
}

let cachedGazeRect = null;
let cachedGazeRectAt = 0;
let cachedGazeRectStarted = null;

function invalidateGazeRect() {
  cachedGazeRect = null;
  cachedGazeRectStarted = null;
  cachedGateTarget = null;
}

function getGazeRect(now) {
  const started = !!window.examStarted;
  if (
    cachedGazeRect &&
    cachedGazeRectStarted === started &&
    now - cachedGazeRectAt < 200
  ) {
    return cachedGazeRect;
  }

  const element = document.getElementById(started ? "examCard" : "examGate");
  if (!element) return null;

  let rect;
  if (!started) {
    const gate = document.getElementById("examGate");
    const card = document.getElementById("examCard");
    if (!gate || !card) return null;

    const previousGateDisplay = gate.style.display;
    const previousCardDisplay = card.style.display;
    const previousCardVisibility = card.style.visibility;
    // Measure the question card in its visible layout while keeping it hidden.
    gate.style.display = "none";
    card.style.display = "flex";
    card.style.visibility = "hidden";
    try {
      rect = card.getBoundingClientRect();
    } finally {
      gate.style.display = previousGateDisplay;
      card.style.display = previousCardDisplay;
      card.style.visibility = previousCardVisibility;
    }
  } else {
    rect = element.getBoundingClientRect();
  }

  if (started) {
    const control = document.getElementById("nextQuestion");
    const controlRect = control?.getBoundingClientRect();
    if (controlRect && controlRect.width > 0 && controlRect.height > 0) {
      const left = Math.min(rect.left, controlRect.left);
      const top = Math.min(rect.top, controlRect.top);
      const right = Math.max(rect.right, controlRect.right);
      const bottom = Math.max(rect.bottom, controlRect.bottom);
      rect = {
        left,
        top,
        right,
        bottom,
        width: right - left,
        height: bottom - top,
      };
    }
  }

  cachedGazeRect = visibleRect(rect);
  cachedGazeRectAt = now;
  cachedGazeRectStarted = started;
  return cachedGazeRect;
}

window.addEventListener("resize", invalidateGazeRect);
window.addEventListener("scroll", invalidateGazeRect, true);
window.visualViewport?.addEventListener("resize", invalidateGazeRect);
window.visualViewport?.addEventListener("scroll", invalidateGazeRect);
 
function resetGazeFilters() {
  posX.reset();
  posY.reset();
  posHist.length = 0;
  fallbackBlendX = 0;
  fallbackBlendY = 0;
  lastFallbackBlendAt = performance.now();
  usingEyeFirstFallbackX = false;
  usingEyeFirstFallbackY = false;
  resetIrisHold();
  resetYBlipFilter();
  exitReset();
  resetBlinkGuard();
  awayMs = 0;
}
let awaySince = 0;
let eyesClosedSince = 0;
let eyeVisibilityBadSince = 0;
const EYE_VISIBILITY_GRACE_MS = 750;
let mobileTouchGraceUntil = 0;
let lastFrameAt = performance.now();
let lastFaceDetected = false;
let lastStallStrikeAt = 0;
let watchedTrack = null;
let lossTimer = null;
let lossDeadline = 0;
const missingSignals = new Set();
let screenLossActive = false;

function isMobileGazePlatform() {
  if (typeof window.__examIsMobilePlatform === "boolean") {
    return window.__examIsMobilePlatform;
  }
  const queryPlatform = new URLSearchParams(location.search).get("platform");
  if (queryPlatform === "mobile" || queryPlatform === "pc")
    return queryPlatform === "mobile";

  const ua = navigator.userAgent || "";
  const platform = navigator.userAgentData?.platform || navigator.platform || "";
  const mobileDevice =
    navigator.userAgentData?.mobile === true ||
    /Android|iPhone|iPad|iPod|IEMobile|Windows Phone/i.test(ua) ||
    (/MacIntel/i.test(platform) && navigator.maxTouchPoints > 1);
  if (mobileDevice) return true;

  const desktopDevice =
    /Windows NT|Macintosh|X11|CrOS|Linux x86_64/i.test(ua) ||
    /Win32|Win64|Windows|MacIntel|Linux x86_64/i.test(platform);
  return desktopDevice ? false : matchMedia("(pointer: coarse)").matches;
}
const MOBILE_GAZE_PLATFORM = isMobileGazePlatform();

// Online exam learning uses the recording-icon gate as its only labeled target.
const online = GazeCore.createOnline(calData, {
  gateWeight: 6,
  maxClicks: 0,
  maxGate: 5,
  maxSpreadPx: 100,
  xOnly: MOBILE_GAZE_PLATFORM,
});
const isRecordingIconLearningSample = (sample) =>
  sample?.gate === true ||
  sample?.source === "recording-icon-gate" ||
  sample?.source === "recording-icon-position-sweep";
const POSITION_HEAD_GAIN = {
  yaw: HEAD_GAIN,
  pitch: HEAD_GAIN,
  roll: HEAD_GAIN,
  cx: 1,
  cy: 1,
  scale: HEAD_GAIN,
};
let calibratedHeadGain = HEAD_GAIN;
function hasFacePositionSweep(samples) {
  const gates = samples.filter(isRecordingIconLearningSample);
  if (gates.length < 5) return false;
  const range = (key) => {
    const values = gates.map((sample) => sample[key]).filter(Number.isFinite);
    return values.length ? Math.max(...values) - Math.min(...values) : 0;
  };
  return range("cx") >= 0.05 && range("cy") >= 0.05;
}

function applyHeadPositionCalibration(samples) {
  if (!hasFacePositionSweep(samples)) {
    calibratedHeadGain = HEAD_GAIN;
    return false;
  }
  if (MOBILE_GAZE_PLATFORM && !online.setXOnly(false)) {
    calibratedHeadGain = HEAD_GAIN;
    console.warn(
      "Face-position samples could not safely enable vertical gaze refitting on this device.",
    );
    return false;
  }
  calibratedHeadGain = POSITION_HEAD_GAIN;
  return true;
}

if (online) {
  try {
    const storedClicks = sessionStorage.getItem("gazeOnlineClicks");
    if (storedClicks) {
      const parsedClicks = JSON.parse(storedClicks);
      const gateSamples = Array.isArray(parsedClicks)
        ? parsedClicks.filter(isRecordingIconLearningSample)
        : [];
      const imported = online.importClicks(gateSamples);
      if (!imported && gateSamples.length)
        console.warn("Saved recording-icon gaze samples failed validation and were discarded.");
      if (imported) applyHeadPositionCalibration(online.exportClicks());
    }
    model = online.getModel();
  } catch (err) {
    console.warn("Could not restore online gaze samples:", err);
  }
}

async function saveGazeLearningSample(samples, source) {
  const sampleList = Array.isArray(samples) ? samples : [samples];
  if (
    !sampleList.length ||
    sampleList.some((sample) => !sample) ||
    !window.httpsCallable ||
    !window.functions
  ) {
    console.warn(
      `Could not save ${source} gaze samples: Firebase Functions is unavailable or the sample list is empty.`,
    );
    return false;
  }

  const payload = {
    platform: window.examGazePlatform || calData.platform,
    samples: sampleList.map((sample) => ({ ...sample, source })),
    ...(typeof window.examData?.examId === "string"
      ? { examId: window.examData.examId }
      : {}),
  };
  const retryableCodes = new Set([
    "functions/deadline-exceeded",
    "functions/internal",
    "functions/unavailable",
  ]);
  let lastError;
  for (let attempt = 1; attempt <= 3; attempt++) {
    try {
      const addGazeLearning = window.httpsCallable(
        window.functions,
        "addGazeLearning",
        { timeout: 10000 },
      );
      const result = await addGazeLearning(payload);
      if (result.data?.success !== true) {
        throw new Error("addGazeLearning did not confirm the samples were saved.");
      }
      console.log(`Saved ${sampleList.length} ${source} gaze samples:`, result.data);
      return true;
    } catch (err) {
      lastError = err;
      if (!retryableCodes.has(err?.code) || attempt === 3) break;
      await new Promise((resolve) => setTimeout(resolve, attempt * 500));
    }
  }
  console.error(`Could not save ${source} gaze sample:`, lastError);
  return false;
}

window.gazeLearningReady = Promise.resolve(window.examGazeCalibrationReady)
  .then((status) => {
    if (!status?.ready || !online) return;

    const persistedSamples = (
      window.examGazeCalibrationRecord?.learningSamples || []
    ).filter(isRecordingIconLearningSample);
    if (!persistedSamples.length) return;

    const currentClicks = online.exportClicks();
    const sampleKey = (sample) =>
      [
        sample.ox,
        sample.oy,
        sample.yaw,
        sample.pitch,
        sample.roll,
        sample.cx,
        sample.cy,
        sample.scale,
        sample.sx,
        sample.sy,
      ].join("|");
    const currentKeys = new Set(currentClicks.map(sampleKey));
    const freshPersistedSamples = persistedSamples.filter(
      (click) => !currentKeys.has(sampleKey(click)),
    );
    const imported = online.importClicks(
      [...freshPersistedSamples, ...currentClicks],
      true,
    );
    if (!imported) {
      console.warn("Saved gaze-learning samples failed validation.");
      return;
    }

    applyHeadPositionCalibration(online.exportClicks());
    model = online.getModel();
    console.log("Restored saved gaze-learning samples:", imported);
  })
  .catch((err) => {
    console.error("Could not restore recording-icon gaze samples:", err);
  });

if (!model) {
  faceText.textContent = "Gaze calibration missing or outdated — please recalibrate.";
  console.warn("No v" + GazeCore.VERSION + " gaze calibration found in localStorage.");
}



function strikesActive() {
  return !!(
    window.examStarted &&
    window.allowStrikes &&
    !window.disableGazeDetection &&
    !window.examFinished
  );
}

// Mark the student as "away" for a given reason; strike once it lasts longer than `ms`.
function flagAway(reason, ms) {
  if (!window.examStarted) {
    let missingSince = 0;
    if (reason === "Face not found" && window.examVisionModelsReady) {
      preGateEyesMissingSince = 0;
      preGateEyesStrikeIssued = false;
      if (!preGateFaceMissingSince) preGateFaceMissingSince = performance.now();
      missingSince = preGateFaceMissingSince;
    } else if (
      reason.startsWith("Both eyes are not clearly detected") &&
      window.examVisionModelsReady
    ) {
      preGateFaceMissingSince = 0;
      preGateFaceStrikeIssued = false;
      if (!preGateEyesMissingSince) preGateEyesMissingSince = performance.now();
      missingSince = preGateEyesMissingSince;
    } else {
      preGateFaceMissingSince = 0;
      preGateEyesMissingSince = 0;
      preGateFaceStrikeIssued = false;
      preGateEyesStrikeIssued = false;
    }

    if (
      missingSince &&
      performance.now() - missingSince >= PRE_GATE_MISSING_VISION_GRACE_MS &&
      ((reason === "Face not found" && !preGateFaceStrikeIssued) ||
        (reason.startsWith("Both eyes are not clearly detected") &&
          !preGateEyesStrikeIssued))
    ) {
      if (reason === "Face not found") {
        preGateFaceStrikeIssued = true;
      } else {
        preGateEyesStrikeIssued = true;
      }
      window.registerStrikeOnce({ allowGateStrike: true }).catch((err) =>
        console.error("Pre-gate missing face/eyes strike failed:", err),
      );
    }
  } else {
    preGateFaceMissingSince = 0;
    preGateEyesMissingSince = 0;
    preGateFaceStrikeIssued = false;
    preGateEyesStrikeIssued = false;
  }

  const gazeRelatedReason =
    reason === "Eyes closed or looking down" ||
    reason === "Looking away detected" ||
    reason.startsWith("Both eyes are not clearly visible");
  if (
    gazeRelatedReason &&
    MOBILE_GAZE_PLATFORM &&
    performance.now() < mobileTouchGraceUntil
  ) {
    awaySince = 0;
    awayMs = 0;
    clearAway();
    return;
  }
  window.GazeMetrics?.onFlag(reason, ms);
  examCard.classList.add("alert");
  gazeBubble.classList.add("alert");
  setVerification(false, reason);
  if (window.allowStrikes) {
    if (!awaySince) awaySince = performance.now();
    if (performance.now() - awaySince > ms) registerStrikeOnce();
  } else {
    awaySince = 0;
  }
}

document.addEventListener("pointerdown", (event) => {
  if (
    !MOBILE_GAZE_PLATFORM ||
    event.pointerType !== "touch" ||
    !window.examStarted ||
    window.examFinished ||
    !(event.target instanceof Element) ||
    !event.target.closest("#examContent .options, #nextQuestion")
  ) {
    return;
  }
  mobileTouchGraceUntil = performance.now() + 900;
  awaySince = 0;
  awayMs = 0;
  eyesClosedSince = 0;
  clearAway();
});

function clearAway() {
  awaySince = 0;
  examCard.classList.remove("alert");
  gazeBubble.classList.remove("alert");
}

function clearFaceLossCountdown(reason) {
  if (reason === undefined) {
    missingSignals.clear();
  } else {
    missingSignals.delete(reason);
  }
  if (missingSignals.size === 0 && lossTimer !== null) {
    clearInterval(lossTimer);
    lossTimer = null;
    lossDeadline = 0;
  }
}

function updateFaceLossWarning() {
  if (!window.examStarted || window.examFinished) {
    clearFaceLossCountdown();
    return;
  }
  if (missingSignals.size === 0) {
    clearFaceLossCountdown();
    return;
  }

  const secondsLeft = Math.max(
    0,
    Math.ceil((lossDeadline - performance.now()) / 1000),
  );
  const reason = Array.from(missingSignals).join(" and ");
  faceText.textContent = `${reason} — submitting in ${secondsLeft}s`;

  if (secondsLeft === 0) {
  console.warn("[auto-submit] triggered by:", reason, {
    camera: window.getCameraHealth?.(),
    screen: {
      hasStream: !!window.cheatCaptureStream,
      active: window.cheatCaptureStream?.active,
      state: window.cheatCaptureStream?.getVideoTracks?.()[0]?.readyState,
      muted: window.cheatCaptureStream?.getVideoTracks?.()[0]?.muted,
    },
  });
  clearFaceLossCountdown();
  faceText.textContent = `${reason} — submitting exam`;
  window.submitExam(true);
}
}

function startFaceLossCountdown(reason) {
  if (!window.examStarted || window.examFinished) return;

  missingSignals.add(reason);
  if (lossTimer === null) {
    lossDeadline = performance.now() + FACE_LOSS_SUBMIT_MS;
    lossTimer = setInterval(updateFaceLossWarning, 200);
  }

  updateFaceLossWarning();
  examCard.classList.add("alert");
  gazeBubble.classList.add("alert");
}

// Camera stopped / frozen / ended / muted.
function cameraLost(reason) {
  window.updateExamGateGaze?.(false);
  setVerification(false, reason);
  examCard.classList.add("alert");
  gazeBubble.classList.add("alert");
  startFaceLossCountdown(reason);
  if (!strikesActive() || document.hidden) return;
  const now = performance.now();
  if (now - lastStallStrikeAt < STALL_STRIKE_INTERVAL_MS) return;
  lastStallStrikeAt = now;
  registerStrikeOnce();
}

function isPcExam() {
  if (typeof window.__examIsPcDoc === "boolean") {
    return window.__examIsPcDoc;
  }
  try {
    if (typeof window.parent.__examIsPc === "boolean") {
      return window.parent.__examIsPc;
    }
  } catch (err) {
    console.warn("Could not read the exam device setting:", err);
  }
  return true;
}

const SCREEN_LOSS_GRACE_MS = 3000;
const SCREEN_RESHARE_MS = 45000;
let screenBadSince = 0;
let screenTimer = null;
let screenDeadline = 0;
let screenLostAt = 0;

function showReshare(show) {
  const modal = document.getElementById("screenShareModal");
  if (modal) {
    modal.style.display = show ? "block" : "none";
    modal.setAttribute("aria-hidden", show ? "false" : "true");
  }
}

function stopScreenCountdown() {
  if (screenTimer !== null) {
    clearInterval(screenTimer);
    screenTimer = null;
  }
  screenDeadline = 0;
  screenLostAt = 0;
  showReshare(false);
}

function restoreScreenShare() {
  if (screenTimer === null) return;
  const durationMs = Math.max(0, performance.now() - screenLostAt);
  stopScreenCountdown();
  if (window.examStarted && !window.examFinished && !window.submitting) {
    window.reportProctorEvent?.("screen_share_restored", durationMs);
  }
}

function startScreenCountdown() {
  if (screenTimer !== null) return;
  screenLostAt = performance.now();
  screenDeadline = performance.now() + SCREEN_RESHARE_MS;
  window.reportProctorEvent?.("screen_share_lost");
  showReshare(true);
  screenTimer = setInterval(() => {
    if (!window.examStarted || window.examFinished || window.submitting) {
      stopScreenCountdown();
      return;
    }

    const secondsLeft = Math.max(
      0,
      Math.ceil((screenDeadline - performance.now()) / 1000),
    );
    const countdown = document.getElementById("reshareLeft");
    if (countdown) countdown.textContent = String(secondsLeft);

    if (secondsLeft === 0) {
      console.warn("[auto-submit] screen share was not restored");
      stopScreenCountdown();
      window.submitExam(true);
    }
  }, 250);
}

function checkScreenShare() {
  if (!window.examStarted || !isPcExam()) {
    screenBadSince = 0;
    if (screenLossActive || screenTimer !== null) {
      screenLossActive = false;
      stopScreenCountdown();
    }
    return;
  }

  const stream = window.cheatCaptureStream;
  const track = stream?.getVideoTracks?.()[0];
  const healthy = !!stream?.active && track?.readyState === "live"; // muted is NOT a loss

  if (healthy) {
    screenBadSince = 0;
    screenLossActive = false;
    restoreScreenShare();
    return;
  }

  const now = performance.now();
  if (!screenBadSince) { screenBadSince = now; return; }
  if (now - screenBadSince < SCREEN_LOSS_GRACE_MS || screenLossActive) return;

  screenLossActive = true;
  console.warn("[screen] lost:", { hasStream: !!stream, state: track?.readyState, muted: track?.muted });
  startScreenCountdown();
  if (strikesActive()) registerStrikeOnce().catch(console.error);
}

window.getCameraHealth = function getCameraHealth() {
  const stream = videoElement.srcObject;
  const track = stream?.getVideoTracks?.()[0];
  const frameAgeMs = Math.max(0, performance.now() - lastFrameAt);
  let status = "ok";

  if (!track || track.readyState !== "live" || track.muted) {
    status = "ended";
  } else if (frameAgeMs > CAMERA_STALL_MS) {
    status = "stalled";
  } else if (!lastFaceDetected) {
    status = "no_face";
  }

  return {
    status,
    frameAgeMs,
    phase: window.examStarted ? "exam" : "gate",
  };
};


function watchCameraTrack() {
  const track = videoElement.srcObject?.getVideoTracks?.()[0];
  if (!track || track === watchedTrack) return;
  watchedTrack = track;
  track.addEventListener("ended", () => cameraLost("Camera stopped or blocked"));
  track.addEventListener("mute", () => cameraLost("Camera stopped or blocked"));
  track.addEventListener("unmute", () => {
    lastFrameAt = performance.now();
  });
}

// Browsers throttle frames while the tab is hidden; don't treat that as a camera failure.
document.addEventListener("visibilitychange", () => {
  if (!document.hidden) lastFrameAt = performance.now();
});

// Watchdog: if onResults stops being called, the camera is dead, frozen or blocked.
setInterval(() => {
  watchCameraTrack();
  checkScreenShare();
  if (document.hidden || window.disableGazeDetection || window.examFinished) return;

  const trackEnded = watchedTrack && watchedTrack.readyState === "ended";
  const stalled = trackEnded || performance.now() - lastFrameAt > CAMERA_STALL_MS;
  if (!stalled) return;

  if (!window.examStarted) {
    // Gate: make sure a frozen camera can't keep a stale "verified" countdown running.
    window.updateExamGateGaze?.(false);
    setVerification(false, "Camera stopped or blocked");
    return;
  }
  cameraLost("Camera stopped or blocked");
}, WATCHDOG_INTERVAL_MS);



function overlayMap(vw, vh) {
  const cw = videoElement.videoWidth, ch = videoElement.videoHeight;
  if (!cw || !ch) return null;
  const fit = getComputedStyle(videoElement).objectFit;
  let sx, sy, ox = 0, oy = 0;
  if (fit === "cover" || fit === "contain") {
    const k = fit === "cover" ? Math.max(vw / cw, vh / ch) : Math.min(vw / cw, vh / ch);
    sx = sy = k; ox = (vw - cw * k) / 2; oy = (vh - ch * k) / 2;
  } else { sx = vw / cw; sy = vh / ch; }
  const mirrored = /^matrix\(-1/.test(getComputedStyle(canvasElement).transform);
  return { cw, ch, sx, sy, ox, oy, mirrored };
}

// YOLO eye overlay is available only while YoloEye debug mode is enabled.
function drawYoloOverlay(vw, vh) {
  const m = overlayMap(vw, vh);
  if (!m || typeof YoloEye.drawYolo !== "function") return;
  YoloEye.drawYolo(canvasCtx, YoloEye.lastGaze, { sx: m.sx, sy: m.sy, ox: m.ox, oy: m.oy, mirrored: m.mirrored });
}

// Small button on the camera preview: hides / shows the face mesh.
// (Set window.GAZE_DEBUG_BUTTON = false before this script loads to not create it.)
function addOverlayToggle() {
  if (window.GAZE_DEBUG_BUTTON === false) return;
  const host = videoElement.parentElement;
  if (!host || document.getElementById("overlayToggleBtn")) return;
  if (getComputedStyle(host).position === "static") host.style.position = "relative";
  const btn = document.createElement("button");
  btn.id = "overlayToggleBtn";
  btn.type = "button";
  btn.style.cssText =
    "position:absolute;top:6px;right:6px;z-index:5;padding:3px 8px;font:600 11px system-ui,sans-serif;" +
    "color:#fff;background:rgba(17,18,23,.78);border:1px solid #66c192;border-radius:4px;cursor:pointer;";
  const paint = () => {
    const on = window.SHOW_FACEMESH !== false;
    btn.textContent = on ? "Hide mesh" : "Show mesh";
    btn.setAttribute("aria-pressed", String(on));
  };
  btn.addEventListener("click", () => {
    const next = window.SHOW_FACEMESH === false;
    window.SHOW_FACEMESH = next;
    paint();
  });
  paint();
  host.appendChild(btn);
}
addOverlayToggle();

async function onResults(results) {

  if (window.submitting || window.examFinished || window.__examTrackingDisposed) return;
  
  lastFrameAt = performance.now(); // heartbeat for the watchdog
  lastFaceDetected =
    Array.isArray(results.multiFaceLandmarks) &&
    results.multiFaceLandmarks.length > 0;
  clearFaceLossCountdown("Camera stopped or blocked");
  if (window.disableGazeDetection) return;
  if (!YoloEye.isReady()) return; // wait for the local model or inference API

  const vw = videoElement.clientWidth, vh = videoElement.clientHeight;
  canvasElement.width = vw;
  canvasElement.height = vh;
  canvasCtx.save();
  canvasCtx.clearRect(0, 0, vw, vh);

  const faces = results.multiFaceLandmarks;
  window.examVisionModelsReady = true;
  window.GazeMetrics?.onModelMetrics({ faceMeshMinConfidence: FACE_MIN_CONF });
  
  // Draw FaceMesh if faces detected
  if (faces && faces.length > 0) {
    for (const landmarks of faces) {
      if (window.SHOW_FACEMESH !== false) {
        const m = overlayMap(vw, vh);
        if (m) {
          // same cover-aware mapping as the camera preview
          canvasCtx.save();
          canvasCtx.translate(m.ox, m.oy);
          drawFaceMesh(canvasCtx, landmarks, m.cw * m.sx, m.ch * m.sy);
          canvasCtx.restore();
        } else drawFaceMesh(canvasCtx, landmarks, vw, vh);
      }
    }
  }

  // Keep the YOLO visualization out of the normal camera preview.
  if (YoloEye.debugEnabled && window.SHOW_YOLO_OVERLAY !== false && faces && faces.length > 0) drawYoloOverlay(vw, vh);

  // No face: left the frame, hand/cover over the lens, etc.
  if (!faces || faces.length === 0) {
    setBlinkHold(false);
    eyesClosedSince = 0;
    resetGazeFilters();
    flagAway("Face not found", FACE_LOST_MS);
    startFaceLossCountdown("Face not found");
    const bubbleHome = window.getExamBubbleHome?.() || {
      x: window.innerWidth / 2,
      y: window.innerHeight / 2,
    };
    targetX = bubbleHome.x;
    targetY = bubbleHome.y;
    updateBubble();
    return;
  }
  clearFaceLossCountdown("Face not found");
  preGateFaceMissingSince = 0;
  preGateFaceStrikeIssued = false;

  // (4) More than one face: someone else is in view.
  if (faces.length > 1) {
    setBlinkHold(false);
    resetIrisHold();
    eyesClosedSince = 0;
    resetBlinkGuard();
    flagAway("Multiple faces detected", MULTI_FACE_MS);
    updateBubble();
    return;
  }

  const lm = faces[0];
  const W = videoElement.videoWidth, H = videoElement.videoHeight;
  if (!W || !H) return;
  const head = GazeCore.extract(lm, W, H);
  if (!model) return;

  // Blink handling with a time limit.
  // Uses MediaPipe's eye-aspect-ratio, NOT the YOLO result: YoloEye.extract returns null when the
  // eyes are closed, which would silently skip this check and give a free pass for closed eyes.
  const now = performance.now();
  const blinkish = blinkGuard(now, head.ear);
  const eyesClosed = head.ear < BLINK_EAR;
  setBlinkHold(eyesClosed || blinkish);
  window.GazeMetrics?.onEye(head.ear, blinkish, head.ear < BLINK_EAR);
  if (eyesClosed) {
    preGateEyesMissingSince = 0;
    preGateEyesStrikeIssued = false;
    if (!eyesClosedSince) eyesClosedSince = now;
    if (now - eyesClosedSince <= BLINK_MAX_MS) {
      updateBubble();
      return; // normal blink: hold last value
    }
    // Eyes closed / lids dropped too long: iris is unreliable, so count it as away.
    flagAway("Eyes closed or looking down", AWAY_MS);
    updateBubble();
    return;
  }
  eyesClosedSince = 0;

  if (blinkish) {
    preGateEyesMissingSince = 0;
    preGateEyesStrikeIssued = false;
    updateBubble();
    return; // hold the last gaze through a blink and brief iris-settling period
  }
  const frameBlinkGeneration = blinkHoldGeneration;

  // Eye features from YOLO (async). Frames that arrive while it is still busy are dropped.
  if (yoloBusy) return;
  

  if (window.submitting || window.examFinished || window.__examTrackingDisposed) return;
  
  yoloBusy = true;
  let raw;
  let eyeTrackingFailed = false;
  try {
    raw = await YoloEye.extract(lm, W, H, videoElement); // lm = full MediaPipe landmarks array
  } catch (err) {
    console.error("YOLO extract failed:", err);
    eyeTrackingFailed = true;
  } finally {
    yoloBusy = false;
  }
  

  if (window.submitting || window.examFinished || window.__examTrackingDisposed) return;
  if (
    frameBlinkGeneration !== blinkHoldGeneration ||
    window.gazeBlinkHolding
  ) return;
  
  window.GazeMetrics?.onRaw(raw);
  if (window.disableGazeDetection) return; // exam may have been submitted while we awaited
  const eyeVisibility = eyeTrackingFailed
    ? {
        visible: false,
        reason: "Eye tracking is unavailable. Check your camera and lighting.",
      }
    : YoloEye.checkEyeVisibility(lm, W, H, videoElement);
  if (!eyeVisibility.visible || !raw) {
    const reason =
      eyeVisibility.reason ||
      "Both eyes are not clearly visible. Improve the lighting and center your face.";
    const failedAt = performance.now();
    if (!eyeVisibilityBadSince) eyeVisibilityBadSince = failedAt;
    examCard.classList.add("alert");
    gazeBubble.classList.add("alert");
    window.updateExamGateGaze?.(false);
    setVerification(false, reason);
    if (
      (window.examStarted &&
        failedAt - eyeVisibilityBadSince >= EYE_VISIBILITY_GRACE_MS) ||
      (!window.examStarted &&
        reason.startsWith("Both eyes are not clearly detected"))
    ) {
      flagAway(reason, AWAY_MS);
    } else if (!window.examStarted) {
      preGateEyesMissingSince = 0;
      preGateEyesStrikeIssued = false;
    }
    updateBubble();
    return;
  }
  eyeVisibilityBadSince = 0;
  preGateEyesMissingSince = 0;
  preGateEyesStrikeIssued = false;
 

// (this is the tail of onResults; `raw`, `model`, `headBase`, `calData`, `online` come from the code above it)
  const tNow = performance.now();
  const f = smoothGaze(raw, tNow);
  if (blinkWarmFrames > 0) {
    blinkWarmFrames--;
    lastGazeT = tNow;
    updateBubble();
    return;
  }
  if (online) online.push(f, tNow); // feed the click-learning buffer

  // Keep rotation terms conservative; full face-position gains are enabled only after a stable sweep.
  const features = {
    ...f,
    ox: limitToCalibratedRange(f.ox, eyeRange.ox),
    oy: limitToCalibratedRange(f.oy, eyeRange.oy),
  };
  const activeModel = window.GAZE_NO_LEARNING ? baseModel : model;
  const headGain = window.GAZE_HEAD_GAIN ?? calibratedHeadGain;
  const p = GazeCore.predict(activeModel, features, headGain);
  const headDev = Math.max(
    Math.abs(f.yaw - headBase.yaw),
    Math.abs(f.pitch - headBase.pitch),
    Math.abs(f.roll - headBase.roll),
  );
  const eyeOnly = GazeCore.predict(activeModel, features, 0);
  let estimateX = p.x * window.innerWidth + biasX;
  const fullEstimateY = p.y * window.innerHeight + biasY;
  let estimateY = fullEstimateY;
  const eyeEstimateX = eyeOnly.x * window.innerWidth + biasX;
  const eyeEstimateY = eyeOnly.y * window.innerHeight + biasY;

  const rect = getGazeRect(tNow);
  if (!rect) return;
  if (rect.width < 20 || rect.height < 20) return;

  if (
    window.SHOW_GAZE_DIAGNOSTICS === true &&
    (!window.__dbgAt || tNow - window.__dbgAt > 1000)
  ) {
    window.__dbgAt = tNow;
    const predictYpx = (candidate, gain) =>
      Math.round(
        GazeCore.predict(candidate, features, gain).y * window.innerHeight,
      );
    const centerRow = (calData?.rows || []).find((row) => row.spot === 0);
    console.log(
      `y px | calib, full head ${predictYpx(baseModel, 1)} | calib, gain ${JSON.stringify(headGain)} ${predictYpx(baseModel, headGain)} | with learning ${predictYpx(model, headGain)} | card center ${Math.round((rect.top + rect.bottom) / 2)}` +
        (centerRow
          ? ` || vs center dot: oy ${(f.oy - centerRow.oy).toFixed(3)} pitch ${(f.pitch - centerRow.pitch).toFixed(2)} cy ${(f.cy - centerRow.cy).toFixed(2)} scale ${(f.scale - centerRow.scale).toFixed(2)}`
          : "") +
        ` || cam ${W}x${H} vs ${calData?.camera?.w ?? "?"}x${calData?.camera?.h ?? "?"}`,
    );
  }

  const inside = (x, y) =>
    x >= rect.left && x <= rect.right && y >= rect.top && y <= rect.bottom;
  const eyeXUsable = !outsideCalibratedRange(f.ox, eyeRange.ox);
  const eyeYUsable = !outsideCalibratedRange(f.oy, eyeRange.oy);
  const eyeFirstFallbackX =
    window.examStarted &&
    headDev >= HEAD_EYE_FALLBACK_MIN_RAD &&
    headDev < HEAD_LIMIT_RAD &&
    eyeXUsable &&
    (estimateX < rect.left || estimateX > rect.right) &&
    eyeEstimateX >= rect.left &&
    eyeEstimateX <= rect.right;
  const eyeFirstFallbackY =
    window.examStarted &&
    headDev >= HEAD_EYE_FALLBACK_MIN_RAD &&
    headDev < HEAD_LIMIT_RAD &&
    eyeYUsable &&
    (estimateY < rect.top || estimateY > rect.bottom) &&
    eyeEstimateY >= rect.top &&
    eyeEstimateY <= rect.bottom;
  const usingEyeFirstFallback = eyeFirstFallbackX || eyeFirstFallbackY;

  const blendDt = Math.min(tNow - lastFallbackBlendAt, 200);
  lastFallbackBlendAt = tNow;
  const blendStep = blendDt / FALLBACK_FADE_MS;
  fallbackBlendX += clampPx(
    (eyeFirstFallbackX ? 1 : 0) - fallbackBlendX,
    -blendStep,
    blendStep,
  );
  fallbackBlendY += clampPx(
    (eyeFirstFallbackY ? 1 : 0) - fallbackBlendY,
    -blendStep,
    blendStep,
  );
  usingEyeFirstFallbackX = eyeFirstFallbackX;
  usingEyeFirstFallbackY = eyeFirstFallbackY;
  estimateX =
    estimateX + (eyeEstimateX - estimateX) * fallbackBlendX;
  const rawEstimateY = filterYBlips(
    fullEstimateY + (eyeEstimateY - fullEstimateY) * fallbackBlendY,
  );
  estimateY = MOBILE_FILTER
    ? stabilizeY(tNow, rawEstimateY, rect)
    : rawEstimateY;

  const spread = recordSpread(tNow, estimateX, estimateY);
  // 1) median of the last 3 gaze estimates removes one-frame "teleports"

  // 3) the CENTRE is clamped to the viewport, so the bubble can sit on the edge (half visible) but never leaves
  const recentEstimates = posHist.slice(-(MOBILE_FILTER ? 7 : 3));
  const mid = (k) =>
    recentEstimates.length < (MOBILE_FILTER ? 7 : 3)
      ? recentEstimates[recentEstimates.length - 1][k]
      : GazeCore.med(recentEstimates.map((q) => q[k]));
  targetX = clampPx(posX.filter(mid("x"), tNow), 0, window.innerWidth);
  targetY = clampPx(posY.filter(mid("y"), tNow), 0, window.innerHeight);

  // Grow from the calibrated baseline radius toward R_MAX using the same spread ratio as the strike rule.
  const baseR = clampPx(0.6 * (calData?.accuracy || 0), R_MIN, R_BASE_MAX);
  const unsureR = Math.min(spread / SPREAD_FULL_PX, 1);
  targetR = Math.min(
    R_MAX,
    baseR + (R_MAX - baseR) * unsureR + HEAD_R_GAIN * headDev,
  );

  if (window.examStarted) {
    const allowed = exitGate(rect, tNow, targetX, targetY);
    targetX = allowed.x;
    targetY = allowed.y;
    const targetOutsideCard =
      targetX < rect.left ||
      targetX > rect.right ||
      targetY < rect.top ||
      targetY > rect.bottom;
    if (MOBILE_FILTER && targetOutsideCard) {
      resetIrisHold();
    } else {
      const held = holdBubbleWhileIrisStill(
        tNow,
        f,
        headDev,
        targetX,
        targetY,
      );
      targetX = held.x;
      targetY = held.y;
    }
  }
  window.GazeMetrics?.onGaze(tNow, estimateX, estimateY, targetX, targetY);
  if (window.SHOW_GAZE_JITTER_METER === true) {
    jitterSamples.push({ t: tNow, rx: estimateX, ry: estimateY, tx: targetX, ty: targetY });
    while (jitterSamples.length && tNow - jitterSamples[0].t > 1000)
      jitterSamples.shift();
    if (tNow - lastJitterLogAt >= 2000 && jitterSamples.length >= 3) {
      lastJitterLogAt = tNow;
      const standardDeviation = (key) => {
        const values = jitterSamples.map((sample) => sample[key]);
        const mean = values.reduce((sum, value) => sum + value, 0) / values.length;
        return Math.sqrt(
          values.reduce((sum, value) => sum + (value - mean) ** 2, 0) /
            values.length,
        );
      };
      console.log(
        `Gaze jitter (1s SD): estimate ${Math.hypot(standardDeviation("rx"), standardDeviation("ry")).toFixed(0)}px; filtered target ${Math.hypot(standardDeviation("tx"), standardDeviation("ty")).toFixed(0)}px`,
      );
    }
  }
 
  const bubbleCenterInside =
    bubbleX > rect.left &&
    bubbleX < rect.right &&
    bubbleY > rect.top &&
    bubbleY < rect.bottom;
  const gateCenterDotInside =
    bubbleX >= rect.left &&
    bubbleX <= rect.right &&
    bubbleY >= rect.top &&
    bubbleY <= rect.bottom;
  // extreme head turn/tilt: the iris landmarks are unreliable there, so judge by pose
  const headOk =
    Math.abs(f.yaw - headBase.yaw) < HEAD_LIMIT_RAD &&
    Math.abs(f.pitch - headBase.pitch) < HEAD_LIMIT_RAD &&
    Math.abs(f.roll - headBase.roll) < HEAD_LIMIT_RAD;
  const gazeFeaturesOk =
    (headOk || usingEyeFirstFallback) &&
    !outsideCalibratedRange(f.ox, eyeRange.ox) &&
    !outsideCalibratedRange(f.oy, eyeRange.oy);
  const gazeOk = bubbleCenterInside && gazeFeaturesOk;
  const mobileTouchGrace =
    MOBILE_GAZE_PLATFORM && tNow < mobileTouchGraceUntil;
  if (window.examStarted && !gazeOk && !mobileTouchGrace) {
    if (!window.awayStartedAt) window.awayStartedAt = Date.now();
  } else if (gazeOk || mobileTouchGrace) {
    window.awayStartedAt = 0;
  }
  if (!window.examStarted) {
    window.updateExamGateGaze?.(gateCenterDotInside);
    const target = gateTarget();
    // The target is known; do not gate learning on the current gaze prediction.
    if (target && gazeFeaturesOk && gateCaptureStartedAt !== null)
      gateRecord(tNow, estimateX, estimateY, target, f);
  } else if (!gateLearned) {
    learnFromGate(tNow);
  }
 
  // Reset immediately when gaze is valid inside the exam card.
  const dtG = Math.min(tNow - lastGazeT, 200);
  lastGazeT = tNow;
  // Previous gradual reset behavior:
  // awayMs = gazeOk || mobileTouchGrace
  //   ? Math.max(0, awayMs - dtG * AWAY_DECAY)
  //   : Math.min(awayMs + dtG, AWAY_MS * 1.6);
  awayMs = gazeOk || mobileTouchGrace
    ? 0
    : Math.min(awayMs + dtG, AWAY_MS * 1.6);
  window.GazeMetrics?.onState(gazeOk, awayMs);
 
  if (awayMs >= AWAY_MS) {
    flagAway("Looking away detected", 0); // alert + strike (registerStrikeOnce rate-limits to one per 1.2 s)
  } else if (!bubbleCenterInside) {
    examCard.classList.add("alert");
    gazeBubble.classList.add("alert");
  } else if (gazeOk) {
    clearAway();
    setVerification(
      true,
      usingEyeFirstFallback
        ? "Eyes centered; accounting for head movement"
        : "Face & eyes centered",
    );
  } else {
    examCard.classList.remove("alert");
    gazeBubble.classList.remove("alert");
  }
  updateBubble();
}