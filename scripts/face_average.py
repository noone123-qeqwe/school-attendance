"""The part of a face template that most faces share, used to tell similar people apart.

SFace gives every face some common content. Two people of the same gender and background
share more of it, and women shared more than men, so they were mistaken for each other more
often. Comparing what is left after removing it narrows that gap.

This is the mean SFace template of 1,830 people in the public FairFace photos (CC BY 4.0),
with each gender and each of the seven FairFace groups counted equally. It describes nobody.
It only suits the SFace model and lighting step in match_profile_face.py: rebuild it, and
check HANDICAP again, if either changes. Results are in docs/biometric-face-architecture.md.
"""

import base64

try:
    import numpy as np
except ImportError:
    np = None  # Same rule as the matcher: only unit tests run without it.

# Removing the shared part lowers every score a little. This puts both scores on one scale,
# so real photos of the same person were refused as often as before.
HANDICAP = 0.058

_AVERAGE = (
    "8peWvR9dmTzOg7A8glsMPY+OIz2AuL08e52kOyKT1jpT4re8CJfQPK50oLyeUnA8u5WuPFFqg7vJ35M8b+uNu3EYLb28vg+9Bttp"
    "vadxo7w7RCC8zinCOg9j07uaxsq8+iyqOvOLYTupNo+6z8GKPLFrNDxro388r4g+PPgNdj2TjRg8W1EoPIYCkTuS0Kw8D/0MvZeB"
    "qjw1FpA8YhQ0OW4aLz1M/xE8gioxu3mMlzyuP2o82SKwvIbvh7zCYxY7pUVPvFsmPDx5Bf+6yEAbPMjXkjw2kk48INnmu5PS27xH"
    "RPw80+8SvVupMrzF+pI751YLPP3TDj0uHL69GpdmvHfCpzhN0JK8p+GwPHKRoTypZJq7K/kiOyAdwzzgz1S8ju6ZOwsqK72qBAk9"
    "qWkjvUtvDLySr1G8bvNUvXIqFTumIZq8gb2APGuDL73pJKW8EEMtvfgCtjspQr08Im4GvV1hTjuGOyi8z4YaO+4XBT3ulik9odMB"
    "PZUu1LwptD48cMD0vJj35zynQKO8F96dPDmyPTt1muq85zegvMUOLb2O5S+8/0wivZv2XLyy7Ik7ywgHPd2PHLsvHIM8tcjkvKlh"
    "o7zDwEi8CZ1BPToQ8DyGzP68GbuSu6OnDTwO+Nm7PYyIu3+/ELzaC0c9ohM0vNPayDzJg9G82GovvJINqTw="
)
AVERAGE = np.frombuffer(base64.b64decode(_AVERAGE), dtype="<f4").astype(np.float64) if np is not None else None


def _own_part(template):
    values = np.asarray(template, dtype=np.float64).reshape(-1)
    values = values / np.linalg.norm(values) - AVERAGE
    return values / np.linalg.norm(values)


def distinct_score(first, second):
    """Cosine score of two SFace templates without the shared part, on the scale of the plain score."""
    score = float(np.dot(_own_part(first), _own_part(second)))
    if not np.isfinite(score):
        # min() would turn a missing score into a perfect one.
        raise RuntimeError("Invalid reference score")
    return min(1.0, score + HANDICAP)
