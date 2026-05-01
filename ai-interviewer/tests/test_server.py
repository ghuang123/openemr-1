import sys, os
sys.path.insert(0, os.path.join(os.path.dirname(__file__), '..'))

import json
import pytest
from fastapi.testclient import TestClient

import unittest.mock as mock

@pytest.fixture
def client():
    with mock.patch.dict(os.environ, {"ANTHROPIC_API_KEY": "test-key"}):
        with mock.patch("anthropic.Anthropic") as mock_anthropic:
            mock_stream = mock.MagicMock()
            mock_stream.__enter__ = mock.MagicMock(return_value=mock_stream)
            mock_stream.__exit__ = mock.MagicMock(return_value=False)
            mock_stream.text_stream = iter([
                "━━━ FEEDBACK ━━━\n",
                "Good answer.\n",
                "━━━ POWER PHRASES ━━━\n",
                "• I shipped this.\n",
                "━━━ COACHING ━━━\n",
                "Lead with DataRobot.\n",
                "━━━ EXAMPLE ANSWER ━━━\n",
                "I've been in AI since 2018.\n",
            ])
            mock_anthropic.return_value.messages.stream.return_value = mock_stream

            from server import app
            yield TestClient(app)


def test_root_serves_html(client):
    resp = client.get("/")
    assert resp.status_code == 200
    assert "text/html" in resp.headers["content-type"]
    assert "<html" in resp.text.lower()


def test_start_returns_first_question(client):
    resp = client.post("/api/start")
    assert resp.status_code == 200
    data = resp.json()
    assert "session_id" in data
    assert "question" in data
    assert "category" in data
    assert "number" in data
    assert data["number"] == 1
    assert len(data["question"]) > 10


def test_start_creates_unique_sessions(client):
    r1 = client.post("/api/start").json()
    r2 = client.post("/api/start").json()
    assert r1["session_id"] != r2["session_id"]


def test_chat_requires_valid_session(client):
    resp = client.post("/api/chat", json={
        "session_id": "nonexistent-session",
        "answer": "My answer"
    })
    assert resp.status_code == 404


def test_chat_streams_response(client):
    session = client.post("/api/start").json()
    resp = client.post("/api/chat", json={
        "session_id": session["session_id"],
        "answer": "I am a PM with 7 years of experience."
    })
    assert resp.status_code == 200
    assert "text/event-stream" in resp.headers["content-type"]
    events = [line for line in resp.text.split("\n") if line.startswith("data:")]
    assert len(events) > 0
    last = json.loads(events[-1][5:])
    assert last.get("done") is True


def test_chat_advances_question_number(client):
    session = client.post("/api/start").json()
    sid = session["session_id"]
    client.post("/api/chat", json={"session_id": sid, "answer": "answer"})
    resp = client.post("/api/next", json={"session_id": sid})
    assert resp.status_code == 200
    data = resp.json()
    assert data["number"] == 2


def test_session_ends_after_all_questions(client):
    session = client.post("/api/start").json()
    sid = session["session_id"]
    for _ in range(10):
        client.post("/api/chat", json={"session_id": sid, "answer": "answer"})
        client.post("/api/next", json={"session_id": sid})
    resp = client.post("/api/next", json={"session_id": sid})
    assert resp.status_code == 200
    data = resp.json()
    assert data.get("done") is True
