from fastapi import FastAPI
from pydantic import BaseModel
import os
import numpy as np
import onnxruntime as ort
from transformers import AutoTokenizer

app = FastAPI()

MODEL_DIR = os.environ.get(
    "LAWSE_ONNX_MODEL_DIR",
    r"C:\Users\amana\Desktop\PakLawRAG\Lawze\storage\app\models\e5-small",
)

# Load tokenizer from local directory (offline, no Hugging Face call).
tokenizer = AutoTokenizer.from_pretrained(MODEL_DIR, local_files_only=True)

# Load the local ONNX model for CPU inference.
session = ort.InferenceSession(
    os.path.join(MODEL_DIR, "model.onnx"),
    providers=["CPUExecutionProvider"],
)

input_names = {inp.name for inp in session.get_inputs()}
output_names = [out.name for out in session.get_outputs()]


class Req(BaseModel):
    inputs: str


def average_pool(last_hidden_state, attention_mask):
    last_hidden = last_hidden_state * attention_mask[..., None]
    token_count = attention_mask.sum(axis=1, keepdims=True)
    token_count = np.maximum(token_count, 1e-9)
    return last_hidden.sum(axis=1) / token_count


def l2_normalize(vec):
    norm = np.linalg.norm(vec, axis=-1, keepdims=True)
    norm = np.maximum(norm, 1e-12)
    return vec / norm


@app.post("/embed")
def embed(req: Req):
    # The Laravel side already applies the e5 query prefix ("query: ").
    # Embed the text as received (offline, local ONNX only — no HF calls).
    text = req.inputs
    batch = tokenizer(
        [text],
        max_length=512,
        padding=True,
        truncation=True,
        return_tensors="np",
    )

    inputs = {}
    for name in input_names:
        if name == "input_ids":
            inputs[name] = batch["input_ids"].astype(np.int64)
        elif name == "attention_mask":
            inputs[name] = batch["attention_mask"].astype(np.int64)
        elif name == "token_type_ids":
            inputs[name] = batch.get(
                "token_type_ids", np.zeros_like(batch["input_ids"])
            ).astype(np.int64)
        else:
            # Unknown input: feed zeros of the same shape as input_ids.
            inputs[name] = np.zeros_like(batch["input_ids"]).astype(np.int64)

    outputs = session.run(output_names, inputs)
    last_hidden_state = outputs[0]
    attention_mask = batch["attention_mask"]

    pooled = average_pool(last_hidden_state, attention_mask)
    normed = l2_normalize(pooled)

    return normed[0].tolist()


@app.get("/health")
def health():
    return {"status": "ok", "model": "local-onnx"}
