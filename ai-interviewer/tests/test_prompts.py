import sys, os
sys.path.insert(0, os.path.join(os.path.dirname(__file__), '..'))

import pytest
from prompts import load_notes, build_system_prompt, QUESTION_POOL, pick_questions

def test_load_notes_returns_string():
    notes = load_notes()
    assert isinstance(notes, str)
    assert len(notes) > 100  # has real content

def test_load_notes_contains_lecture_content():
    notes = load_notes()
    # At least one lecture topic should appear
    keywords = ['tool calling', 'agent', 'eval', 'observability', 'MCP', 'security', 'SDLC', 'OpenEMR']
    found = [k for k in keywords if k.lower() in notes.lower()]
    assert len(found) >= 2, f"Expected lecture keywords, found only: {found}"

def test_build_system_prompt_has_all_four_layers():
    prompt = build_system_prompt()
    assert 'hiring manager' in prompt.lower()           # Layer 1: persona
    assert 'DataRobot' in prompt                        # Layer 2: Grace's bio
    assert 'FEEDBACK' in prompt                         # Layer 4: coaching format
    assert 'POWER PHRASES' in prompt                    # Layer 4: coaching format
    assert 'EXAMPLE ANSWER' in prompt                   # Layer 4: coaching format

def test_build_system_prompt_has_graces_numbers():
    prompt = build_system_prompt()
    assert '$1.2M' in prompt
    assert '13' in prompt   # 13 AI strategies at DataRobot
    assert '10,000' in prompt or '10000' in prompt  # daily active users

def test_question_pool_has_enough_questions():
    assert len(QUESTION_POOL) >= 20

def test_question_pool_covers_all_categories():
    categories = {q['category'] for q in QUESTION_POOL}
    required = {'opener', 'bridge', 'technical', 'project', 'compliance', 'product', 'curveball', 'closing'}
    missing = required - categories
    assert not missing, f"Missing categories: {missing}"

def test_pick_questions_returns_ten():
    questions = pick_questions()
    assert len(questions) == 10

def test_pick_questions_starts_with_opener():
    questions = pick_questions()
    assert questions[0]['category'] == 'opener'

def test_pick_questions_ends_with_closing():
    questions = pick_questions()
    assert questions[-1]['category'] == 'closing'

def test_pick_questions_randomizes_middle():
    # Run twice — middle questions should differ at least once in 5 runs
    results = [tuple(q['text'] for q in pick_questions()[1:-1]) for _ in range(5)]
    assert len(set(results)) > 1, "Middle questions never varied across 5 runs"
