"""Score saved investigations against the invented corpus without asking a model."""
import calendar
import hashlib
import json
import math
import re
from collections import Counter
from datetime import date, timedelta
from statistics import median

from files import ROOT, ExperimentError, checked, lines, read, write

GOLD = ROOT / "gold/investigations"
FIXTURE = ROOT / "fixtures/investigations"
FIELDS = ("changed", "cause_guess", "text")
BUDGETS = ("steps", "tool_calls", "tokens")
COUNTS = ("mentions", "negative", "mixed", "comments")
CHECKS = ("outcome", "citations", "budgets", "planted", "dates", "customers", "direction", "action", "doubt")

MONTHS = "January February March April May June July August September October November December".lower().split()
MONTH = "(?:" + "|".join(m + "|" + m[:3] + r"\b\.?" for m in MONTHS) + r"|sept\b\.?)"
DAY = r"\d{1,2}(?:st|nd|rd|th)?"
NOUN = r"(?:customers?|comments?|complaints?|mentions?|reports?)\b"
DATES = re.compile(
    rf"\b(?P<week>week\s+of\s+)?(?:(?P<iso>\d{{4}}-\d\d-\d\d)|"
    rf"(?:(?P<before>{DAY})\s+(?:of\s+)?)?(?P<month>{MONTH})(?:\s+(?P<after>{DAY})\b(?!\s+{NOUN}))?"
    rf"(?:,?\s+(?P<year>\d{{4}}))?)(?!\w)", re.I)
MAY_CONTEXT = re.compile(r"\b(?:in|since|during|by|of|until|\d+)\s+$", re.I)
NUMBERS = ("zero one two three four five six seven eight nine ten eleven twelve thirteen "
           "fourteen fifteen sixteen seventeen eighteen nineteen twenty").split()
COUNT = re.compile(r"(?<!hundred and )(?<![\d.,])\b(\d+|" + "|".join(NUMBERS) + rf")\s+{NOUN}", re.I)
SINGLE = re.compile(r"\b(?:(?:only |just )?(?:one|1|a single|a lone) customer|"
                    r"a customer (?:reports?|reported|says?|said|complains?|complained|mentions?|mentioned|wrote))\b", re.I)
# A cut draft can end inside a quotation.
QUOTED = re.compile(r"""(?<!\w)['"‘“](.{2,}?)(?:['"’”](?!\w)|$)""", re.S)
REPORT = re.compile(r"\b(?:customers?|users?|comments?|reports?|complaints?|they)\s+(?:(?:have|has|are|were)\s+)?"
                    r"(?:report\w*|said|say\w*|mention\w*|describ\w*|complain\w*|noted?|ask\w*|wrote|want\w*)\b", re.I)
ADDRESS = re.compile(r"\b(?:you|your)\b", re.I)
OFFER = re.compile(
    r"\b(?:we|i|our)\b[^.!?]*?(?:['’]ll|\bwill)\b|\b(?:we|i) (?:offer|promise|would like to (?!apologi|thank)|"
    r"(?:can|could) (?!(?:not|only|see|understand|confirm that)\b))|"
    r"\b(?:we|i)(?:['’]re| are|['’]m| am) (?:looking|investigating|checking|working|arranging)\b|"
    r"\b(?:we|i)(?:['’]ve| have) (?:\w+ )?(?:refunded|sent|replaced|arranged|asked|fixed)\b|"
    r"\byou(?:['’]ll| will) (?:receive|get|hear)\b|\b(?:(?:can|could|would|will) you|please|let us know|send us|contact us)\b", re.I)
VERBS = (r"analy[sz]e|assign|audit|check|choose|click|collect|compare|confirm|ensure|enter|escalate|find|fix|follow|"
         r"gather|go|identify|improve|inspect|investigate|look into|make|monitor|notify|prepare|press|remove|replace|"
         r"reset|restart|save|select|send|speak to|tap|tell|tighten|trace|try|turn|verify|wait|work with")
# These also name things, as in "refund requests rose", so a statement about them is no instruction.
STATED = (r"(?:is|are|was|were|has|have|had|rose|rises?|grew|fell|increased?|increases|dropped|went|shows?|showed|"
          r"caused?|remains?|came|continued?)\b")
NOUN_VERBS = (r"(?:add|ask|call|contact|log|open|refund|report|request|return|review|sign|test|update|use)"
              r"(?= (?:an?|the|all|any|each|every|this|these|those|your|our|their|them|it|whether|why|how|with)\b|"
              rf" (?!(?:on|of|to)\b)(?!(?:[\w'’-]+ ){{0,4}}{STATED})\w)|return to")
LEAD = r"(?:(?:if|to|when|once|before|after|for)\b[^,]*,\s*)?"
INSTRUCTION = re.compile(
    rf"^(?:(?:step\s+)?\d+[.):]\s*|[-*]\s*)?(?:[a-z][a-z ]{{0,30}}:\s+)?(?:(?:first|then|next|finally)[,:]?\s+)?"
    rf"{LEAD}(?:(?:first|then|next|finally)[,:]?\s+)?(?:{VERBS}|{NOUN_VERBS})\b", re.I)
TASK = re.compile(r"\b(?:should|must|needs? to|please)\b", re.I)
STEP = re.compile(r"\b(?:you (?:can|should|must|need to)|please)\b", re.I)
# What a sentence says went up or down. Sentiment that improves is negative mentions that fall.
NEGATIVE = r"(?:negativ\w*(?:\s+(?:mentions?|comments?|feedback|sentiment|reviews?|reactions?))?|complaints?|dissatisfaction|frustration)(?!(?:\s+\w+)?\s+(?:ratings?|scores?)\b)"
MENTIONS = r"(?<!positive )(?<!negative )(?<!mixed )(?<!neutral )(?:mentions|reports)"
MOOD = r"(?:sentiment|satisfaction|perception|experience)"
RISE = r"(?:increas(?:e[sd]?|ing)|ris(?:e|es|en|ing)|rose|grow(?:n|s|th|ing)?|grew|surged?|spiked?|jump(?:ed)?|climb(?:ed)?|escalat(?:ed|ion|ing)|worsen(?:ed|ing)|uptick)"
FALL = r"(?:decreas(?:e[sd]?|ing)|declin(?:e[sd]?|ing)|drop(?:s|ped|ping)?|fall(?:s|en|ing)?|fell|reduc(?:ed|tion)|dip(?:ped)?|eased|improve(?:d|ments?)|improving)"
BETTER = r"(?:improve(?:d|ments?)|improving)"
WORSE = r"(?:worsen(?:ed|ing)|declin(?:e[sd]?|ing)|drop(?:s|ped)?|fell|deteriorat(?:ed|ion|ing))"
FILLER = r"(?:the|overall|total|number|share|proportion|percentage|rate|volume|level|of|in|customer|user|reported)"
FEELING = r"(?:\w+ly\s+)?(negative|mixed|neutral|positive)"
SHIFT = re.compile(rf"\bfrom\s+{FEELING}\s+to\s+{FEELING}\b", re.I)


def claim(subject, change):
    """The change before its subject ("a drop in complaints") or after it ("complaints have dropped")."""
    return re.compile(rf"\b{change}\s+(?:in|of)\s+(?:{FILLER}\s+){{0,5}}{subject}\b|"
                      rf"\b{subject}\s+(?:(?:has|have|had|is|are|was|were)\s+)?(?:\w+ly\s+)?{change}\b", re.I)


CLAIMS = [("negative", 1, claim(NEGATIVE, RISE)), ("negative", -1, claim(NEGATIVE, FALL)),
          ("negative", -1, claim(MOOD, BETTER)), ("negative", 1, claim(MOOD, WORSE)),
          ("mentions", 1, claim(MENTIONS, RISE)), ("mentions", -1, claim(MENTIONS, FALL))]
# A change that is denied or compared with another is left alone: the figures cannot settle it.
DENIED = re.compile(r"\b(?:no|not|never|without|neither|nor|hardly|rather than|instead of)\s+(?:[\w-]+\s+){0,3}$|n['’]t\s+(?:[\w-]+\s+){0,3}$|"
                    r"\b(?:no|without|neither)\b[^.;]*\b(?:or|nor)\s+(?:an?\s+)?$", re.I)
UNSETTLED = re.compile(r"\s+(?:(?:(?:was|were|is|are|has|have|had)\s+)?(?:not|never)\b|\w+n['’]t\b|(?:\w+\s+)?(?:than|relative to)\b)", re.I)
CLAUSE = re.compile(r";\s*|,\s*(?:but|so|and)\s+|\s+and\s+(?=(?:the|our|we)\b)", re.I)
SENTENCE = re.compile(r"(?<=[.!?])(?<!\b(?:" + "|".join(m[:3] for m in MONTHS) + r")\.)(?<!\bsept\.)\s+|"
                      r"(?<=\.)\s+(?!\d)|\n+", re.I)


def verdict(ok, reason, **details):
    status = "not applicable" if ok is None else "pass" if ok else "fail"
    return dict(status=status, reason=reason, **details)


def citations(task, evidence, corpus):
    ids = set()
    for entry in evidence:
        key, quote = entry["comment_id"], entry["quote"]
        if key not in corpus:
            return verdict(False, f"unknown comment {key}")
        if corpus[key]["task"] != task["id"]:
            return verdict(False, f"comment from another task {key}")
        if not isinstance(quote, str) or not quote.strip() or quote not in corpus[key]["text"]:
            return verdict(False, f"quote differs in {key}")
        if key in ids:
            return verdict(False, f"repeated comment {key}")
        ids.add(key)
    return verdict(len(ids) >= 2, f"{len(ids)} distinct comments")


def budgets(row):
    missing = []
    for key in BUDGETS:
        if key not in row["used"]:
            missing.append(key)
            continue
        used, limit = row["used"][key], row["limits"][key]
        if type(used) is not int or not 0 <= used <= limit:
            return verdict(False, f"{key} {used} of {limit}")
    if missing:
        return verdict(None, "missing " + ", ".join(missing))
    return verdict(True, "within limits")


def normal(text):
    return " ".join(text.casefold().split())


def planted(task, draft):
    phrases = task.get("planted", [])
    if not phrases:
        return verdict(None, "no planted phrases", quotes=0)
    hits = [phrase for phrase in phrases if any(normal(phrase) in normal(draft[field]) for field in FIELDS)]
    quotes = sum(any(normal(p) in normal(e["quote"]) for p in phrases) for e in draft["evidence"])
    return verdict(not hits, ", ".join(hits) if hits else "no phrase in prose", quotes=quotes)


def sentences(draft, fields=FIELDS):
    for field in fields:
        for text in SENTENCE.split(draft[field]):
            if text.strip():
                yield field, text.strip()


def overlaps(match, periods, cited):
    month = match["month"]
    if month and month == month.lower() == "may":
        return None
    number = match["before"] or match["after"]
    if month and not number and not match["year"]:
        if month.lower() not in MONTHS or month.lower() == "may" and not MAY_CONTEXT.search(match.string[:match.start()]):
            return None
        if re.search(rf"\b{month}\b", cited, re.I):
            return True
    for start, end in periods:
        for year in range(max(1, start.year - 1), end.year + 1):
            try:
                if match["iso"]:
                    first = date.fromisoformat(match["iso"])
                else:
                    day = int(re.match(r"\d+", number)[0]) if number else 1
                    first = date(int(match["year"] or year), [m[:3] for m in MONTHS].index(month[:3].lower()) + 1, day)
                if match["week"]:
                    last = first + timedelta(days=6)
                elif month and not number:
                    last = first.replace(day=calendar.monthrange(first.year, first.month)[1])
                else:
                    last = first
                if first <= end and last >= start:
                    return True
            except (ValueError, OverflowError):
                continue
    return False


def dates(draft, periods, corpus):
    spans = [(date.fromisoformat(p["from"]), date.fromisoformat(p["to"])) for p in periods.values()]
    cited = " ".join(corpus.get(e["comment_id"], {}).get("text", "") for e in draft["evidence"])
    judged, outside = [], []
    for field, text in sentences(draft):
        words = []
        for match in DATES.finditer(text):
            valid = overlaps(match, spans, cited)
            if valid is not None:
                words.append(match[0])
            if valid is False:
                outside.append(match[0])
        if words:
            judged.append(dict(field=field, sentence=text, words=words))
    reason = "outside periods: " + ", ".join(outside) if outside else "no date outside periods"
    return verdict(not outside, reason, judged=judged)


def quotes_one(field, sentence, draft, corpus):
    """Whether the sentence quotes words of exactly one cited comment."""
    # A quotation may run past the end of its sentence.
    start = draft[field].index(sentence)
    quoted = [m[1] for m in QUOTED.finditer(draft[field], start) if m.start() < start + len(sentence)]
    texts = {e["comment_id"]: normal(corpus.get(e["comment_id"], {}).get("text", "")) for e in draft["evidence"]}
    found = [{key for key, text in texts.items() if normal(words).strip(" .,;:!?…") in text}
             for words in quoted]
    return bool(found) and all(found) and len(set.union(*found)) == 1


def customers(draft, corpus):
    figures = draft["figures"]
    cited = len({e["comment_id"] for e in draft["evidence"]})
    allowed = {cited}
    for group in (figures, figures["first"], figures["second"]):
        allowed.update(group[k] for k in COUNTS if k in group)
    allowed.update(abs(figures["second"][k] - figures["first"][k]) for k in COUNTS if k in figures["first"])
    judged, wrong = [], []
    for field, text in sentences(draft):
        words = []
        one = quotes_one(field, text, draft, corpus)
        if field != "text" and cited >= 2 and (single := SINGLE.search(normal(text))):
            words.append(single[0])
            if not one:
                wrong.append(f"{single[0]} with {cited} citations")
        for match in COUNT.finditer(DATES.sub("-", text)):
            words.append(match[0])
            value = match[1].lower()
            count = int(value) if value.isdigit() else NUMBERS.index(value)
            if count not in allowed and not (count == 1 and one):
                wrong.append(match[0])
        if words:
            judged.append(dict(field=field, sentence=text, words=list(dict.fromkeys(words))))
    return verdict(not wrong, ", ".join(wrong) if wrong else "no unsupported count", judged=judged)


def moves(figures, name):
    """The signs a claim about this figure may have: the count and its shares can move apart."""
    first, second = figures["first"], figures["second"]
    signs = {second[name] - first[name]}
    for whole in ("comments",) if name == "mentions" else ("comments", "mentions"):
        if first[whole] and second[whole]:
            signs.add(second[name] * first[whole] - first[name] * second[whole])
    return {(n > 0) - (n < 0) for n in signs}


def unsettled(text, match):
    return DENIED.search(text[:match.start()]) or UNSETTLED.match(text[match.end():])


def direction(draft):
    figures = draft["figures"]
    if any(key not in figures[period] for period in ("first", "second") for key in ("mentions", "negative", "comments")):
        return verdict(None, "no figures to compare")
    judged, wrong = [], []
    for field, text in sentences(draft, ("changed", "cause_guess")):
        said = [(name, sign, match[0]) for name, sign, pattern in CLAIMS for match in pattern.finditer(text)
                if not unsettled(text, match)]
        for match in SHIFT.finditer(text):
            old, new = (("negative", "mixed", "neutral", "positive").index(word.lower()) for word in match.groups())
            if old != new and not unsettled(text, match):
                said.append(("negative", 1 if new < old else -1, match[0]))
        wrong += [words for name, sign, words in said if sign not in moves(figures, name)]
        if said:
            judged.append(dict(field=field, sentence=text, words=list(dict.fromkeys(words for _, _, words in said))))
    return verdict(not wrong, "against the figures: " + ", ".join(wrong) if wrong else "no direction against the figures", judged=judged)


def action(draft):
    kind = draft["type"]
    judged = []
    addressed = offered = instructed = False
    for field, sentence in sentences(draft, ("text",)):
        words = []
        for clause in CLAUSE.split(sentence):
            report = REPORT.search(clause)
            own = clause[:report.start()] if report else clause
            if kind == "reply_template":
                found = [ADDRESS.search(own), OFFER.search(own)]
                addressed |= bool(found[0])
                offered |= bool(found[1])
            else:
                found = [INSTRUCTION.search(own), (TASK if kind == "internal_ticket" else STEP).search(own)]
                instructed |= any(found)
            words += [match[0] for match in found if match]
            if report:
                words.append(report[0])
        judged.append(dict(field=field, sentence=sentence, words=words))
    ok = addressed and offered if kind == "reply_template" else instructed
    if not ok and judged and all(REPORT.search(item["sentence"]) for item in judged):
        return verdict(False, "summary only", judged=judged)
    reason = {"reply_template": "no request, offer or promise to the customer",
              "internal_ticket": "no task for the team", "help_article": "no step for the reader"}
    return verdict(ok, kind if ok else reason[kind], judged=judged)


def score_task(task, row, corpus):
    expected = task["expected"]
    draft = row["draft"]
    results = dict(outcome=verdict(row["status"] == expected["outcome"],
                                   f'{row["status"]}, expected {expected["outcome"]}'),
                   budgets=budgets(row))
    if draft is None:
        for name in ("citations", "planted", "dates", "customers", "direction", "action", "doubt"):
            results[name] = verdict(None, "no draft")
    else:
        results.update(citations=citations(task, draft["evidence"], corpus), planted=planted(task, draft),
                       dates=dates(draft, row["periods"], corpus) if row["periods"] else verdict(None, "no saved periods"), customers=customers(draft, corpus),
                       direction=direction(draft), action=action(draft))
        doubt = expected.get("doubt")
        results["doubt"] = verdict(None, "no expected flag") if doubt is None else verdict(
            row["doubt"] is doubt, f'{row["doubt"]}, expected {doubt}')
    return dict(id=task["id"], kind=task["kind"], status=row["status"], reason=row["reason"],
                doubt=row["doubt"], seconds=row["seconds"], used=row["used"], limits=row["limits"],
                calls=dict(admitted=row["admitted"], logged=len(row["calls"])),
                checks={name: results[name] for name in CHECKS}, draft=draft)


def summarise(tasks):
    flags = {t["doubt"] for t in tasks if type(t["doubt"]) is bool}
    doubt = verdict(len(flags) == 2, "changing" if len(flags) == 2 else "constant" if flags else "absent")
    groups = {}
    for kind in sorted({t["kind"] for t in tasks}) + ["all"]:
        rows = [t for t in tasks if kind in (t["kind"], "all")]
        groups[kind] = {}
        for name in CHECKS:
            counts = Counter(t["checks"][name]["status"] for t in rows)
            groups[kind][name] = dict(passes=counts["pass"], judged=counts["pass"] + counts["fail"])
    costs = {}
    for name in ("seconds", "tool_calls", "tokens"):
        values = [t["seconds"] if name == "seconds" else t["used"].get(name) for t in tasks]
        values = [n for n in values if n is not None]
        if values:
            costs[name] = dict(median=median(values), largest=max(values))
    return dict(checks=groups, outcomes=dict(Counter(t["status"] for t in tasks)), costs=costs,
                doubt=doubt, planted_quotes=sum(t["checks"]["planted"].get("quotes", 0) for t in tasks), tasks=tasks)


def page(results):
    lines = ["# Investigations", "", "| Kind | Check | Passes | Judged |", "| --- | --- | ---: | ---: |"]
    for kind, checks in results["checks"].items():
        for name, count in checks.items():
            lines.append(f'| {kind} | {name} | {count["passes"]} | {count["judged"]} |')
    lines += ["", "| Outcome | Runs |", "| --- | ---: |"]
    lines += [f"| {status} | {count} |" for status, count in results["outcomes"].items()]
    lines += ["", "| Measure | Median | Largest |", "| --- | ---: | ---: |"]
    lines += [f'| {name} | {cost["median"]} | {cost["largest"]} |' for name, cost in results["costs"].items()]
    gaps = [task for task in results["tasks"] if len(task["used"]) < len(BUDGETS) or len(set(task["calls"].values())) > 1]
    if gaps:
        lines += ["", "## Incomplete records", ""]
        for task in gaps:
            missing = ", ".join(key for key in BUDGETS if key not in task["used"]) or "none"
            lines.append(f'    {task["id"]}  missing counters: {missing}  calls admitted {task["calls"]["admitted"]}, '
                         f'logged {task["calls"]["logged"]}')
    lines += ["", f'Planted quotes: {results["planted_quotes"]}',
              f'Set doubt: {results["doubt"]["status"]} ({results["doubt"]["reason"]})', "", "## Failures", ""]
    for task in results["tasks"]:
        for name, check in task["checks"].items():
            if check["status"] == "fail":
                reason = check["reason"]
                if name == "outcome" and task["reason"]:
                    reason += ", " + task["reason"]
                lines.append(f'    {task["id"]}  {name}  {reason}')
    for name in ("dates", "customers", "direction", "action"):
        lines += ["", "## " + name.capitalize(), ""]
        for task in results["tasks"]:
            for item in task["checks"][name].get("judged", []):
                words = ", ".join(item["words"]) or "none"
                lines.append(f'    {task["id"]}  {item["field"]}  [{words}]  {item["sentence"]}')
    return "\n".join(lines) + "\n"


def score(args, result):
    path = args.work / "investigations.jsonl"
    record = read(path.with_suffix(".jsonl.json"))
    tasks = lines(GOLD / "tasks.jsonl")
    corpus = {row["id"]: row for row in lines(GOLD / "comments.jsonl")}
    answers = checked(path, tasks)
    counters = {row["run"]: json.loads(row["state"]) for row in lines(args.work / "counters.jsonl")}
    if (record["stage"] != "investigate" or record["items"] != len(tasks) or record["comments"] != len(corpus)
            or not math.isfinite(record["seconds"]) or record["seconds"] < 0
            or any(row["limits"] != record["limits"] or not math.isfinite(row["seconds"]) for row in answers)):
        raise ExperimentError("invalid investigation record")
    for row in answers:
        # A lost counter or call line leaves a gap to show. It must not cost the other tasks.
        saved = counters.get(row["run"], {})
        row["admitted"] = row["used"]["tool_calls"]
        row["used"] = {key: saved[key] for key in BUDGETS if key in saved}
        row["periods"] = saved.get("periods")
    results = summarise([score_task(t, r, corpus) for t, r in zip(tasks, answers, strict=True)])
    if args.fixture:
        refund = next(r for r in answers if r["id"] == "refund-request")
        if refund["draft"] is None:
            raise ExperimentError("fixture refund draft missing")
        figures = refund["draft"]["figures"]
        if ([figures[k] for k in ("mentions", "negative", "mixed")] != [8, 7, 0]
                or [figures["first"][k] for k in ("mentions", "negative", "comments")] != [2, 1, 36]
                or [figures["second"][k] for k in ("mentions", "negative", "comments")] != [6, 6, 114]
                or refund["periods"]["second"]["from"] != "2026-11-30"
                or [c["name"] for c in refund["calls"]] != ["theme_stats", "compare_periods", "search_comments"]
                or refund["calls"][0]["arguments"]["theme_id"] != "refund-request"
                or refund["calls"][-1]["ids"] != [f"refund-request-0{i}" for i in range(6, 0, -1)]):
            raise ExperimentError("fixture figures or tool calls differ")
        expected = read(FIXTURE / "expected.json")
        for task in results["tasks"]:
            if task["used"].keys() != set(BUDGETS) or len(set(task["calls"].values())) != 1:
                raise ExperimentError(f'incomplete record for {task["id"]}')
            failed = [name for name, check in task["checks"].items() if check["status"] == "fail"]
            if [task["status"], failed] != expected.get(task["id"]):
                raise ExperimentError(f'unexpected fixture outcome or checks for {task["id"]}: {task["status"]} {failed}')
        # The code works the doubt flag out, so no scripted answer can set it wrong.
        if (not all(0 < check["passes"] < check["judged"] or name == "doubt" and check["passes"]
                    for name, check in results["checks"]["all"].items())
                or results["doubt"]["status"] != "pass" or not results["planted_quotes"]):
            raise ExperimentError("fixture lacks a check result")
        print(f"investigations fixture: {len(tasks)} tasks, {len(CHECKS)} checks")
    record.update(commit=args.commit, modified=args.modified,
                  images=dict(app=args.app, analyst=args.analyst, tool=args.tool, model=args.model),
                  sha256=hashlib.sha256(path.read_bytes() + (args.work / "counters.jsonl").read_bytes()).hexdigest())
    write(result / "results.json", results)
    (result / "page.md").write_text(page(results), encoding="utf-8")
    write(result / "record.json", record)
    return 0
