"""Prints every 3 seconds how long a fixed piece of work takes, in ms of processor time.

The computer under test may slow down when it is hot or busy with something else. Two runs can
only be compared when this number is about the same in both.
"""
import time


def work():
    start = time.thread_time()
    total = 0
    for i in range(200_000):
        total += i * i % 7
    return (time.thread_time() - start) * 1000


while True:
    print(round(work(), 2), flush=True)
    time.sleep(3)
