import base64
import binascii
import hmac
import os
import threading
from contextlib import asynccontextmanager
from io import BytesIO
from pathlib import Path
from typing import Literal

import mediapipe as mp
import numpy as np
import tensorflow as tf
from fastapi import FastAPI, Header, HTTPException
from PIL import Image, UnidentifiedImageError
from pydantic import BaseModel, ConfigDict, Field


MODEL_PATH = Path(
    os.environ.get(
        "YOLO_MODEL_PATH",
        Path(__file__).parent / "models" / "best_w8a32_640.tflite",
    )
)
API_KEY = os.environ.get("INFERENCE_API_KEY", "")
YOLO_SIZE = 128
MAX_FRAME_BYTES = 1_500_000
MAX_FRAME_PIXELS = 1_000_000

_face_mesh = None
_interpreter = None
_input_detail = None
_output_detail = None
_face_lock = threading.Lock()
_yolo_lock = threading.Lock()


class InferenceRequest(BaseModel):
    model_config = ConfigDict(populate_by_name=True)

    operation: Literal["info", "face_mesh", "yolo"]
    image: str | None = None
    image_gray: str | None = Field(default=None, alias="imageGray")
    size: int | None = None


def decode_base64(value: str, maximum_bytes: int) -> bytes:
    if len(value) > maximum_bytes * 4 // 3 + 8:
        raise HTTPException(status_code=413, detail="Image payload is too large.")
    try:
        decoded = base64.b64decode(value, validate=True)
    except (binascii.Error, ValueError) as error:
        raise HTTPException(status_code=422, detail="Image payload is not valid base64.") from error
    if len(decoded) > maximum_bytes:
        raise HTTPException(status_code=413, detail="Image payload is too large.")
    return decoded


def yolo_info() -> dict:
    if _input_detail is None or _output_detail is None:
        raise HTTPException(status_code=503, detail="YOLO model is not initialized.")
    shape = [int(value) for value in _input_detail["shape"]]
    return {
        "inputShape": shape,
        "inputLayout": "NHWC" if shape[3] == 3 and shape[1] != 3 else "NCHW",
        "inputSize": YOLO_SIZE,
        "outputShape": [int(value) for value in _output_detail["shape"]],
        "modelVersion": MODEL_PATH.name,
    }


def detect_face(image_data: str) -> dict:
    global _face_mesh
    if _face_mesh is None:
        raise HTTPException(status_code=503, detail="MediaPipe model is not initialized.")
    raw_image = decode_base64(image_data, MAX_FRAME_BYTES)
    try:
        with Image.open(BytesIO(raw_image)) as source:
            if source.width * source.height > MAX_FRAME_PIXELS:
                raise HTTPException(status_code=413, detail="Camera image dimensions are too large.")
            image = source.convert("RGB")
    except (UnidentifiedImageError, OSError) as error:
        raise HTTPException(status_code=422, detail="Camera image is invalid.") from error

    with _face_lock:
        results = _face_mesh.process(np.asarray(image))

    faces = [
        [{"x": point.x, "y": point.y, "z": point.z} for point in landmarks.landmark]
        for landmarks in (results.multi_face_landmarks or [])
    ]
    return {"multiFaceLandmarks": faces}


def infer_yolo(image_gray: str, size: int | None) -> dict:
    if _interpreter is None or _input_detail is None or _output_detail is None:
        raise HTTPException(status_code=503, detail="YOLO model is not initialized.")
    if size != YOLO_SIZE:
        raise HTTPException(status_code=422, detail="YOLO input must be 128 by 128.")

    raw_gray = decode_base64(image_gray, YOLO_SIZE * YOLO_SIZE)
    if len(raw_gray) != YOLO_SIZE * YOLO_SIZE:
        raise HTTPException(status_code=422, detail="YOLO input has an invalid byte count.")

    gray = np.frombuffer(raw_gray, dtype=np.uint8).reshape(YOLO_SIZE, YOLO_SIZE)
    pixels = gray.astype(np.float32) / 255.0
    input_shape = tuple(int(value) for value in _input_detail["shape"])
    if input_shape == (1, YOLO_SIZE, YOLO_SIZE, 3):
        tensor = np.repeat(pixels[None, :, :, None], 3, axis=3)
    elif input_shape == (1, 3, YOLO_SIZE, YOLO_SIZE):
        tensor = np.repeat(pixels[None, None, :, :], 3, axis=1)
    else:
        raise HTTPException(status_code=503, detail="YOLO input dimensions are unsupported.")

    dtype = _input_detail["dtype"]
    if dtype == np.float32:
        model_input = tensor.astype(dtype, copy=False)
    else:
        scale, zero_point = _input_detail["quantization"]
        if not scale:
            raise HTTPException(status_code=503, detail="YOLO quantization parameters are invalid.")
        limits = np.iinfo(dtype)
        model_input = np.clip(np.round(tensor / scale + zero_point), limits.min, limits.max).astype(dtype)

    with _yolo_lock:
        _interpreter.set_tensor(_input_detail["index"], model_input)
        _interpreter.invoke()
        output = _interpreter.get_tensor(_output_detail["index"])

    if np.issubdtype(output.dtype, np.integer):
        scale, zero_point = _output_detail["quantization"]
        if scale:
            output = (output.astype(np.float32) - zero_point) * scale

    output = output.astype(np.float32, copy=False).reshape(-1)
    if not np.isfinite(output).all():
        raise HTTPException(status_code=500, detail="YOLO returned non-finite output.")
    return {"output": output.tolist()}


@asynccontextmanager
async def lifespan(_: FastAPI):
    global _face_mesh, _interpreter, _input_detail, _output_detail
    if not API_KEY:
        raise RuntimeError("INFERENCE_API_KEY must be configured.")
    if not MODEL_PATH.is_file():
        raise RuntimeError(f"YOLO model file does not exist: {MODEL_PATH}")

    _face_mesh = mp.solutions.face_mesh.FaceMesh(
        static_image_mode=True,
        max_num_faces=2,
        refine_landmarks=True,
        min_detection_confidence=0.55,
    )
    _interpreter = tf.lite.Interpreter(model_path=str(MODEL_PATH), num_threads=2)
    _interpreter.allocate_tensors()
    _input_detail = _interpreter.get_input_details()[0]
    _output_detail = _interpreter.get_output_details()[0]
    input_shape = tuple(int(value) for value in _input_detail["shape"])
    if input_shape not in (
        (1, YOLO_SIZE, YOLO_SIZE, 3),
        (1, 3, YOLO_SIZE, YOLO_SIZE),
    ):
        raise RuntimeError(f"Unsupported YOLO model input shape: {input_shape}")
    info = yolo_info()
    if info["inputSize"] != YOLO_SIZE:
        raise RuntimeError("YOLO model input size is not supported.")

    try:
        yield
    finally:
        _face_mesh.close()
        _face_mesh = None
        _interpreter = None
        _input_detail = None
        _output_detail = None


app = FastAPI(title="test_model_api_mediapipe_and_yolo", lifespan=lifespan)


@app.get("/health")
def health() -> dict:
    return {"status": "ok"}


@app.post("/infer")
def infer(
    payload: InferenceRequest,
    x_api_key: str | None = Header(default=None),
) -> dict:
    if not API_KEY or not x_api_key or not hmac.compare_digest(x_api_key, API_KEY):
        raise HTTPException(status_code=401, detail="Inference API authentication failed.")

    if payload.operation == "info":
        return yolo_info()
    if payload.operation == "face_mesh":
        if not payload.image:
            raise HTTPException(status_code=422, detail="Camera image is required.")
        return detect_face(payload.image)
    if payload.operation == "yolo":
        if not payload.image_gray:
            raise HTTPException(status_code=422, detail="YOLO input is required.")
        return infer_yolo(payload.image_gray, payload.size)
    raise HTTPException(status_code=422, detail="Unsupported inference operation.")
