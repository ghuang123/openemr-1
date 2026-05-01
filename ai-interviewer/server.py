import os
import json
import uuid
from pathlib import Path
from dotenv import load_dotenv
from fastapi import FastAPI, HTTPException
from fastapi.responses import HTMLResponse, StreamingResponse
from pydantic import BaseModel
from openai import OpenAI

MODEL = "google/gemini-2.0-flash-001"

load_dotenv()

from prompts import build_system_prompt, pick_questions

app = FastAPI()

_system_prompt: str = ""
_sessions: dict[str, dict] = {}

HTML_PATH = Path(__file__).parent / "index.html"


@app.on_event("startup")
async def startup():
    global _system_prompt
    _system_prompt = build_system_prompt()
    print(f"[startup] System prompt ready ({len(_system_prompt):,} chars)")


class ChatRequest(BaseModel):
    session_id: str
    answer: str

class NextRequest(BaseModel):
    session_id: str


@app.get("/", response_class=HTMLResponse)
async def root():
    return HTML_PATH.read_text(encoding="utf-8")


@app.post("/api/start")
async def start_session():
    session_id = str(uuid.uuid4())
    questions  = pick_questions()
    _sessions[session_id] = {
        "questions":     questions,
        "current_index": 0,
        "history":       [],
    }
    first = questions[0]
    return {
        "session_id": session_id,
        "question":   first["text"],
        "category":   first["category"],
        "number":     1,
        "total":      len(questions),
    }


@app.post("/api/next")
async def next_question(req: NextRequest):
    session = _sessions.get(req.session_id)
    if not session:
        raise HTTPException(status_code=404, detail="Session not found")

    session["current_index"] += 1
    idx = session["current_index"]

    if idx >= len(session["questions"]):
        return {"done": True}

    q = session["questions"][idx]
    return {
        "question": q["text"],
        "category": q["category"],
        "number":   idx + 1,
        "total":    len(session["questions"]),
    }


@app.post("/api/chat")
async def chat(req: ChatRequest):
    session = _sessions.get(req.session_id)
    if not session:
        raise HTTPException(status_code=404, detail="Session not found")

    idx      = session["current_index"]
    question = session["questions"][idx]["text"]

    user_message = f"QUESTION ASKED: {question}\n\nMY ANSWER: {req.answer}"
    session["history"].append({"role": "user", "content": user_message})
    messages = list(session["history"])

    async def generate():
        client    = OpenAI(
            api_key=os.getenv("OPENROUTER_API_KEY"),
            base_url="https://openrouter.ai/api/v1",
        )
        full_text = ""

        try:
            stream = client.chat.completions.create(
                model=MODEL,
                max_tokens=1500,
                messages=[{"role": "system", "content": _system_prompt}] + messages,
                stream=True,
            )
            for chunk in stream:
                text = chunk.choices[0].delta.content or ""
                if text:
                    full_text += text
                    yield f"data: {json.dumps({'token': text})}\n\n"

        except Exception as e:
            yield f"data: {json.dumps({'error': str(e)})}\n\n"
            return

        session["history"].append({"role": "assistant", "content": full_text})
        yield f"data: {json.dumps({'done': True})}\n\n"

    return StreamingResponse(
        generate(),
        media_type="text/event-stream",
        headers={
            "Cache-Control":     "no-cache",
            "X-Accel-Buffering": "no",
        },
    )


if __name__ == "__main__":
    import uvicorn
    uvicorn.run("server:app", host="0.0.0.0", port=8000, reload=True)
