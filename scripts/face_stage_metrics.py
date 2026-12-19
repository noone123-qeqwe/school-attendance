"""Request-local timing of matcher stages, without retaining input data."""
from contextlib import contextmanager
from contextvars import ContextVar
from functools import wraps
from time import perf_counter_ns


_active = ContextVar("face_stage_metrics", default=None)


@contextmanager
def collect_stages():
    state = {"times": {}, "stack": []}
    token = _active.set(state)
    try:
        yield state["times"]
    finally:
        _active.reset(token)


def timed_stage(name):
    def decorate(function):
        @wraps(function)
        def wrapped(*args, **kwargs):
            state = _active.get()
            if state is None:
                return function(*args, **kwargs)
            frame = [perf_counter_ns(), 0]
            state["stack"].append(frame)
            try:
                return function(*args, **kwargs)
            finally:
                elapsed = perf_counter_ns() - frame[0]
                state["stack"].pop()
                if state["stack"]:
                    state["stack"][-1][1] += elapsed
                # Exclusive time avoids counting nested detection or embedding twice.
                state["times"][name] = state["times"].get(name, 0) + max(0, elapsed - frame[1])
        return wrapped
    return decorate


def milliseconds(times):
    return {name: round(ns / 1_000_000, 3) for name, ns in times.items()}
