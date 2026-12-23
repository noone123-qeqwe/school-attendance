import unittest
from unittest import mock

import numpy as np

import scripts.match_profile_face as m
from scripts import face_average as average


def cosine(first, second, _metric=None):
    a, b = np.ravel(first).astype(float), np.ravel(second).astype(float)
    return float(a @ b / np.linalg.norm(a) / np.linalg.norm(b))


class FaceAverageTests(unittest.TestCase):
    def setUp(self):
        self.rec = mock.Mock()
        self.rec.match.side_effect = cosine
        self.rng = np.random.default_rng(3)
        self.shared = average.AVERAGE / np.linalg.norm(average.AVERAGE)

    def template(self, shared, person):
        person = person / np.linalg.norm(person)
        return (shared * self.shared + person).astype(np.float32).reshape(1, 128)

    def test_the_average_is_a_direction_not_a_whole_face(self):
        self.assertEqual((128,), average.AVERAGE.shape)
        self.assertTrue(np.isfinite(average.AVERAGE).all())
        # A real template has length 1. Much shorter means people cancelled out, as an average should.
        self.assertTrue(.1 < np.linalg.norm(average.AVERAGE) < .5)

    def test_it_can_refuse_a_match_but_never_add_one(self):
        for _ in range(300):
            person = self.rng.normal(size=128)
            first = self.template(self.rng.uniform(0, 1.2), person)
            second = self.template(self.rng.uniform(0, 1.2), person + self.rng.normal(size=128) * self.rng.uniform(0, 3))
            self.assertLessEqual(m.best_reference_score([first], second, self.rec), cosine(first, second) + 1e-6)

    def test_people_who_only_share_the_common_part_no_longer_match(self):
        one, other = self.rng.normal(size=(2, 128))
        first, second = self.template(.95, one), self.template(.95, other)
        self.assertGreaterEqual(cosine(first, second), .388)
        self.assertLess(m.best_reference_score([first], second, self.rec), .363)

    def test_the_same_person_still_matches(self):
        person = self.rng.normal(size=128)
        first = self.template(.3, person)
        second = self.template(.3, person + self.rng.normal(size=128) * .8)
        self.assertGreater(m.best_reference_score([first], second, self.rec), .388)
        self.assertAlmostEqual(1.0, m.best_reference_score([first], first, self.rec), places=5)

    def test_turned_faces_keep_the_plain_score_their_limit_was_set_on(self):
        first, second = self.template(.9, self.rng.normal(size=128)), self.template(.9, self.rng.normal(size=128))
        self.assertAlmostEqual(cosine(first, second), m.best_reference_score([first], second, self.rec, frontal=False), places=5)

    def test_an_unusable_score_is_an_error_not_a_match(self):
        self.rec.match.side_effect = None
        self.rec.match.return_value = .9
        with np.errstate(all="ignore"), self.assertRaises(RuntimeError):
            m.best_reference_score([np.zeros((1, 128), np.float32)], np.ones((1, 128), np.float32), self.rec)


if __name__ == "__main__":
    unittest.main()
