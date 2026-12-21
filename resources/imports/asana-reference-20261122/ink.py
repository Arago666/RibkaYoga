"""Render a fitted mannequin as editable RibkaYoga strokes."""

from math import dist, sqrt
from uuid import NAMESPACE_URL, uuid5


INK = "#151515"
EQUIPMENT_INK = "#5d625e"
SIZE = 1024


def mix(a, b, t):
    return [a[0] + (b[0] - a[0]) * t, a[1] + (b[1] - a[1]) * t]


def cross(a, b):
    return a[0] * b[1] - a[1] * b[0]


def crossing(a, b, c, d):
    v = [b[0] - a[0], b[1] - a[1]]
    w = [d[0] - c[0], d[1] - c[1]]
    offset = [c[0] - a[0], c[1] - a[1]]
    determinant = cross(v, w)
    if abs(determinant) < 1e-6:
        return None
    t = cross(offset, w) / determinant
    u = cross(offset, v) / determinant
    return t if 0 <= t <= 1 and 0 <= u <= 1 else None


def circle_cut(a, b, center, radius):
    x, y = a[0] - center[0], a[1] - center[1]
    dx, dy = b[0] - a[0], b[1] - a[1]
    aa = dx * dx + dy * dy
    bb = 2 * (x * dx + y * dy)
    cc = x * x + y * y - radius * radius
    discriminant = bb * bb - 4 * aa * cc
    if aa < 1e-6 or discriminant <= 0:
        return None
    root = sqrt(discriminant)
    return ((-bb - root) / (2 * aa), (-bb + root) / (2 * aa))


def visible_segments(path, head, radius, foreground=()):
    """Leave a short gap at a crossing where a limb passes behind another."""
    stroke = []
    travelled = 0
    total = sum(dist(a, b) for a, b in zip(path, path[1:]))
    for a, b in zip(path, path[1:]):
        span = dist(a, b)
        if span < 1e-5:
            continue
        exclusions = []
        circle = circle_cut(a, b, head, radius)
        if circle:
            exclusions.append(circle)
        for upper in foreground:
            for c, d in zip(upper, upper[1:]):
                t = crossing(a, b, c, d)
                if t is None:
                    continue
                # Endpoints are intentional joints or contacts such as a hand on a shin.
                location = travelled + t * span
                if min(location, total - location) < 12:
                    continue
                point = mix(a, b, t)
                if min(dist(point, upper[0]), dist(point, upper[-1])) < 8:
                    continue
                gap = 4 / span
                exclusions.append((t - gap, t + gap))
        start = 0
        for lo, hi in sorted(exclusions) + [(1, 1)]:
            lo, hi = max(0, lo), min(1, hi)
            if hi < start or lo > 1:
                continue
            if lo > start:
                left, right = mix(a, b, start), mix(a, b, lo)
                if not stroke or dist(stroke[-1], left) > 1e-4:
                    if len(stroke) > 1:
                        yield stroke
                    stroke = [left]
                stroke.append(right)
            start = max(start, hi)
        travelled += span
    if len(stroke) > 1:
        yield stroke


def drawing(key, pose):
    head = pose["head"]
    radius = pose["head_radius"]
    shoulder_frame = pose.get("girdles", [])
    spine = [pose["torso"], pose["neck"], *shoulder_frame]
    arms, legs = pose["arms"], pose["legs"]
    far = [arms[1], legs[1]]
    near = [legs[0], arms[0]]
    props = [item["points"] for item in pose["props"] if len(item["points"]) > 1]
    bounds = [point for line in spine + near + far + props for point in line]
    bounds += [[head[0] - radius, head[1] - radius], [head[0] + radius, head[1] + radius]]
    lo = [min(point[i] for point in bounds) for i in (0, 1)]
    hi = [max(point[i] for point in bounds) for i in (0, 1)]
    # A figure is fitted as a whole. Its body ratio never depends on the canvas fit.
    scale = 844 / max(hi[0] - lo[0], hi[1] - lo[1], 220)
    center = mix(lo, hi, 0.5)
    elements = []

    def transform(point):
        return {
            "x": round(SIZE / 2 + (point[0] - center[0]) * scale, 3),
            "y": round(SIZE / 2 + (point[1] - center[1]) * scale, 3),
        }

    def add(kind, points, relative_width=1, color=INK):
        elements.append({
            "id": str(uuid5(NAMESPACE_URL, f"ribkayoga-20261122:{key}:{len(elements)}")),
            "kind": kind,
            "width": round(min(10.0, max(6.8, 3.5 * scale)) * relative_width, 3),
            "rotation": 0,
            "color": color,
            "points": [transform(point) for point in points],
        })

    for prop in props:
        add("pen", prop, 0.8, EQUIPMENT_INK)
    for index, line in enumerate(far):
        for segment in visible_segments(line, head, radius, spine + near + far[index + 1:]):
            add("pen", segment, 0.88)
    for line in spine:
        for segment in visible_segments(line, head, radius):
            add("pen", segment)
    for index, line in enumerate(near):
        for segment in visible_segments(line, head, radius, near[index + 1:]):
            add("pen", segment)
    add("ellipse", [[head[0] - radius, head[1] - radius], [head[0] + radius, head[1] + radius]])
    return {
        "format": "ribka-drawing",
        "version": 2,
        "width": SIZE,
        "height": SIZE,
        "smoothing": 0,
        "elements": elements,
    }
