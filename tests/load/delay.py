"""Adds a fixed delay to everything this network namespace sends (Linux "netem"), like a database in another data centre.

    delay.py <milliseconds>    0 removes it. Needs NET_ADMIN.
"""
import socket
import struct
import sys

ms = float(sys.argv[1])
NLM_F_REQUEST, NLM_F_ACK, NLM_F_REPLACE, NLM_F_CREATE = 1, 4, 0x100, 0x400
RTM_NEWQDISC, RTM_DELQDISC, TC_H_ROOT = 36, 37, 0xFFFFFFFF


def attr(kind, value):
    size = 4 + len(value)
    return struct.pack("HH", size, kind) + value + b"\0" * (-size % 4)


t2us, us2t, resolution = [int(x, 16) for x in open("/proc/net/psched").read().split()[:3]]
ticks = int(ms * 1000 * t2us / us2t * resolution / 1000000)
# tc_netem_qopt: latency, limit, loss, gap, duplicate, jitter
options = struct.pack("IIIIII", ticks, 100000, 0, 0, 0, 0)
head = struct.pack("BxxxiIII", socket.AF_UNSPEC, socket.if_nametoindex("eth0"), 0x10000, TC_H_ROOT, 0)
if ms:
    kind, flags, body = RTM_NEWQDISC, NLM_F_REQUEST | NLM_F_ACK | NLM_F_CREATE | NLM_F_REPLACE, head + attr(1, b"netem\0") + attr(2, options)
else:
    kind, flags, body = RTM_DELQDISC, NLM_F_REQUEST | NLM_F_ACK, head
link = socket.socket(socket.AF_NETLINK, socket.SOCK_RAW, socket.NETLINK_ROUTE)
link.send(struct.pack("IHHII", 16 + len(body), kind, flags, 1, 0) + body)
error = struct.unpack("i", link.recv(4096)[16:20])[0]
print("delay", ms, "ms" if not error else f"failed: error {-error}")
sys.exit(1 if error else 0)
