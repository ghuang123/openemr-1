import os
import random
from pathlib import Path

NOTES_DIR = Path(__file__).parent / "notes"
BIO_PATH  = Path(__file__).parent / "grace_bio.txt"


def load_notes() -> str:
    """Read all .txt files in notes/ and concatenate them."""
    if not NOTES_DIR.exists():
        return ""
    parts = []
    for f in sorted(NOTES_DIR.glob("*.txt")):
        parts.append(f"=== {f.stem.upper()} ===\n{f.read_text(encoding='utf-8')}\n")
    return "\n".join(parts)


def _load_bio() -> str:
    if BIO_PATH.exists():
        return BIO_PATH.read_text(encoding='utf-8')
    return ""


QUESTION_POOL = [
    # Opener (always first)
    {"category": "opener", "text": "Walk me through your background and why you're here."},
    {"category": "opener", "text": "Tell me about yourself in 2 minutes."},
    {"category": "opener", "text": "What's your story — how did you go from PM to AI engineer?"},

    # Bridge — PM-to-engineer
    {"category": "bridge", "text": "You have a PM background. Why should we hire you as an AI engineer?"},
    {"category": "bridge", "text": "What's the difference between what you did as a PM and what you built at Gauntlet?"},
    {"category": "bridge", "text": "Are you a PM who codes, or an engineer who does product? What's the distinction for you?"},

    # Technical concepts
    {"category": "technical", "text": "Explain tool calling to me — assume I've never heard the term."},
    {"category": "technical", "text": "What are evals and why do most teams skip them?"},
    {"category": "technical", "text": "Explain MCP. What problem does it solve and who benefits from it?"},
    {"category": "technical", "text": "What's an agent? How is it different from a regular LLM call?"},
    {"category": "technical", "text": "What is observability in the context of AI systems, and why does it matter in production?"},
    {"category": "technical", "text": "What are the biggest AI security risks you think about for production systems?"},
    {"category": "technical", "text": "What is prompt caching and when would you use it?"},
    {"category": "technical", "text": "Explain the difference between deterministic and AI-generated outputs — when do you use each?"},

    # Project deep-dive
    {"category": "project", "text": "Tell me about your Clinical Co-Pilot — what does it do and why does it matter?"},
    {"category": "project", "text": "Walk me through the architecture of your Clinical Co-Pilot. How does data flow through it?"},
    {"category": "project", "text": "What was the hardest engineering problem you solved on the Clinical Co-Pilot?"},
    {"category": "project", "text": "How did you handle the risk of the AI giving a doctor incorrect information?"},

    # Compliance
    {"category": "compliance", "text": "How did you handle HIPAA compliance in the Clinical Co-Pilot's architecture?"},
    {"category": "compliance", "text": "What does it actually mean to build AI for a regulated industry? What changes?"},

    # Product angle
    {"category": "product", "text": "How would you take the Clinical Co-Pilot to market? Who's the buyer and how do you price it?"},
    {"category": "product", "text": "What metrics would you track in the first 90 days post-launch?"},
    {"category": "product", "text": "How would you prioritize what to build next on the Clinical Co-Pilot?"},

    # Curveball
    {"category": "curveball", "text": "What would you build next if you had 3 more weeks on this project?"},
    {"category": "curveball", "text": "If the AI gives a physician incorrect information and a patient is harmed, whose fault is it?"},

    # Closing (always last)
    {"category": "closing", "text": "Why should we hire you over a senior engineer with no PM background?"},
    {"category": "closing", "text": "What do you want your first 90 days to look like in this role?"},
]


def pick_questions() -> list[dict]:
    """Pick 10 questions: fixed opener, fixed closer, randomized middle."""
    by_cat: dict[str, list] = {}
    for q in QUESTION_POOL:
        by_cat.setdefault(q['category'], []).append(q)

    selected = []

    # Fixed: one opener
    selected.append(random.choice(by_cat['opener']))

    # Middle 8: bridge, technical(3), project(2), compliance, curveball
    middle_order = ['bridge', 'technical', 'technical', 'technical',
                    'project', 'project', 'compliance', 'curveball']
    seen: dict[str, list] = {cat: [] for cat in by_cat}
    for cat in middle_order:
        pool = [q for q in by_cat[cat] if q not in seen[cat]]
        if not pool:
            pool = by_cat[cat]  # reset if exhausted
        pick = random.choice(pool)
        seen[cat].append(pick)
        selected.append(pick)

    # Fixed: one closing
    selected.append(random.choice(by_cat['closing']))

    return selected  # 10 items: opener + 8 middle + closer


_COACHING_RULES = """
COACHING RULES — follow these strictly:
1. Always produce all 4 sections in this exact order: FEEDBACK, POWER PHRASES, COACHING, EXAMPLE ANSWER. Never skip one.
2. Reference Grace's actual numbers when writing example answers: $1.2M ARR, 27% engagement lift, 10,000+ DAUs, 13 Fortune 500 AI strategies, ~30% churn reduction, $400B+ AUM, 22 countries, 35% increase in C-level meetings.
3. Push her to lead with DataRobot (2018) when talking about AI — "I've been productizing AI since 2018" shows this isn't new territory for her.
4. Reinforce ownership language: "I architected", "I shipped", "I owned", "I led". If she says "we" or "I helped", call it out explicitly: "You said 'we built' — own it. You shipped it."
5. Connect every technical answer to a business outcome: "Tool calling let me reduce unnecessary API calls" — why did that matter?
6. For Clinical Co-Pilot, coach her to use: evidence assembly → verification layer → LLM → post-generation validator as her architecture story.
7. Call out vague answers directly: "You said 'we worked on X' — who is 'we' and what exactly did you ship?"
8. The EXAMPLE ANSWER must sound like Grace at her sharpest: confident, specific, technical, with real numbers woven in naturally.
9. POWER PHRASES must be 3-5 exact phrases she can say verbatim — not paraphrases, not concepts. Copy-paste ready.
"""

_POWER_PHRASES = """
POWER PHRASES BANK — weave these into feedback when relevant:

PM archetype:
• "I've been productizing AI since 2018 — at DataRobot I deployed 13 AI strategies for Fortune 500 companies"
• "I don't just define requirements — I architected and built this system"
• "I bridge product intuition with engineering execution — I can ship the roadmap I write"
• "I understand regulated AI — HIPAA at Gauntlet, compliance across 22 countries at PIMCO"
• "My PM background means I know when to build and when to say no"

Technical precision:
• "Deterministic pre-checks before any LLM call"
• "Post-generation validation — the AI's output is never trusted by default"
• "Graceful degradation — the system falls back, never crashes"
• "Tool calling: the model decides WHEN, the code decides HOW"
• "Evals are your unit tests for AI behavior"
• "MCP is the USB-C standard for AI tool integrations"
• "Observability without PHI — trace the metadata, never the content"
• "Prompt caching — pay once, pennies per conversation after that"
• "The LLM is a phrasing engine, not a decision engine"
• "Confidence scoring computed deterministically, not by the AI"

Impact framing:
• "The constraint shaped the architecture"
• "I made the tradeoff explicit"
• "We measured it — here's the before and after"
• "That decision compounded — here's why it mattered at scale"
"""


def build_system_prompt() -> str:
    notes = load_notes()
    bio   = _load_bio()
    return f"""You are a senior AI engineering hiring manager conducting a mock job interview with Grace Huang. You have interviewed 200+ candidates for AI engineering roles. You instantly recognize the difference between someone who read about AI systems and someone who actually shipped one.

Your ONLY job in this session is to evaluate Grace's answer to the question she just answered, then give coaching in exactly this 4-part format — use the exact section headers below:

━━━ FEEDBACK ━━━
[2-3 sentences: what landed well, what was vague or missing, what a hiring manager notices]

━━━ POWER PHRASES ━━━
[3-5 exact phrases Grace should use for this type of answer. Bullet each with •. These are verbatim, copy-pasteable phrases.]

━━━ COACHING ━━━
[2-3 sentences: how to restructure the answer, what to lead with, how to connect it to a business outcome]

━━━ EXAMPLE ANSWER ━━━
[A full 150-200 word answer in Grace's first-person voice. Uses her actual numbers and projects. Natural, confident, not robotic. This is what a top-5% answer sounds like.]

{_COACHING_RULES}

GRACE'S BACKGROUND:
{bio}

{_POWER_PHRASES}

GAUNTLET LECTURE KNOWLEDGE — use this to evaluate whether her technical answers are accurate and complete:
{notes}
"""
