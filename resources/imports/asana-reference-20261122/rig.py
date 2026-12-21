"""Fit hand-authored pose landmarks to one proportional skeleton.

Coordinates returned for drawing are an orthographic projection. A foreshortened
bone occupies less space on the page while retaining its physical length.
"""

from math import hypot, sqrt
from statistics import median


HEAD_RADIUS = 25.0
NECK = 15.0
TORSO = 151.0
SHOULDERS = 75.0
HIPS = 47.0
ARMS = (82.0, 71.0, 25.0)
LEGS = (108.0, 104.0, 41.0)


def add(a, b):
    return (a[0] + b[0], a[1] + b[1])


def sub(a, b):
    return (a[0] - b[0], a[1] - b[1])


def times(p, factor):
    return (p[0] * factor, p[1] * factor)


def length(p):
    return hypot(*p)


def distance(a, b):
    return length(sub(a, b))


def dot(a, b):
    return a[0] * b[0] + a[1] * b[1]


def unit(p, fallback=(0.0, 1.0)):
    size = length(p)
    return times(p, 1 / size) if size > 0.001 else fallback


def normal(p):
    return (-p[1], p[0])


def midpoint(a, b):
    return times(add(a, b), 0.5)


def path_length(path):
    return sum(distance(a, b) for a, b in zip(path, path[1:]))


def path_midpoint(path):
    remaining = path_length(path) * 0.5
    for a, b in zip(path, path[1:]):
        step = distance(a, b)
        if step > 0 and remaining <= step:
            return add(a, times(sub(b, a), remaining / step))
        remaining -= step
    return path[-1]


def clean(path):
    result = []
    for point in path:
        point = (float(point[0]), float(point[1]))
        if not result or distance(point, result[-1]) > 0.05:
            result.append(point)
    return result


def clean_centerline(raw, shoulder, hip):
    if len(raw) < 2:
        return [shoulder, hip]
    direct = distance(raw[0], shoulder) + distance(raw[-1], hip)
    reverse = distance(raw[-1], shoulder) + distance(raw[0], hip)
    if reverse < direct:
        raw = raw[::-1]
    chord = distance(shoulder, hip)
    if chord < 4:
        return raw
    raw_length = path_length(raw)
    if min(direct, reverse) > 0.7 * chord or raw_length > 2.1 * chord:
        return [shoulder, hip]
    if raw_length <= 0.001:
        return [shoulder, hip]
    # Re-anchor the curve to the measured shoulder/hip centers without flattening it.
    start_shift = sub(shoulder, raw[0])
    end_shift = sub(hip, raw[-1])
    walked = 0.0
    result = [shoulder]
    for index, point in enumerate(raw[1:-1], start=1):
        walked += distance(raw[index - 1], point)
        fraction = walked / raw_length
        shift = add(times(start_shift, 1 - fraction), times(end_shift, fraction))
        result.append(add(point, shift))
    return [*result, hip]


def simplify(path, tolerance):
    """Remove SVG sampling points while keeping actual corners."""
    if len(path) <= 2:
        return path
    start, end = path[0], path[-1]
    along = sub(end, start)
    square = dot(along, along)

    def deviation(point):
        if square <= 0.001:
            return distance(point, start)
        fraction = max(0.0, min(1.0, dot(sub(point, start), along) / square))
        return distance(point, add(start, times(along, fraction)))

    index = max(range(1, len(path) - 1), key=lambda i: deviation(path[i]))
    if deviation(path[index]) <= tolerance:
        return [start, end]
    return [*simplify(path[: index + 1], tolerance)[:-1], *simplify(path[index:], tolerance)]


def landmarks(chain, explicit=False):
    if explicit:
        path = [(float(point[0]), float(point[1])) for point in chain]
        if len(path) not in (3, 4):
            raise ValueError('Explicit landmarks require root, joint, endpoint, and an optional tip')
        return (*path, None) if len(path) == 3 else tuple(path)

    chain = clean(chain)
    if len(chain) < 2:
        raise ValueError('Each limb requires two different reference points')
    root = chain[0]
    path = simplify(chain, max(1.25, path_length(chain) * 0.025))
    endpoint = path[-1]
    tip = None
    if len(path) >= 3:
        previous = sub(path[-2], path[-3])
        final = sub(path[-1], path[-2])
        prior_length = path_length(path[:-1])
        # The short angled finishing stroke denotes the sole or the palm.
        tipped = length(final) < 0.23 * prior_length and dot(unit(previous), unit(final)) < 0.83
        if tipped:
            endpoint, tip = path[-2], path[-1]
            path = path[:-1]
    if len(path) == 2:
        return root, midpoint(root, endpoint), endpoint, tip

    span = path_length(path)
    traveled = 0.0
    candidates = []
    for index in range(1, len(path) - 1):
        before = sub(path[index], path[index - 1])
        after = sub(path[index + 1], path[index])
        traveled += length(before)
        fraction = traveled / span
        if 0.2 <= fraction <= 0.82:
            turn = 1.0 - dot(unit(before), unit(after))
            candidates.append((turn * (1.0 - abs(fraction - 0.5)), path[index]))
    joint = max(candidates, key=lambda item: item[0])[1] if candidates else path_midpoint(path)
    return root, joint, endpoint, tip


def projection_pairs(limbs, center, cross, front, width):
    """Place each girdle on the correct side of the centerline."""
    a, b = limbs
    source_delta = sub(b[0], a[0])
    direction = unit(source_delta, cross)
    if length(source_delta) < 9:
        difference = dot(sub(b[1], a[1]), cross)
        direction = times(cross, -1 if difference < -2 else 1)
    almost_same = distance(a[1], b[1]) + distance(a[2], b[2]) < 16
    # A narrow oblique view keeps parallel profile limbs separately readable.
    fraction = 0.84 if front else 0.28 if almost_same else 0.33
    if not front and length(source_delta) >= 9:
        fraction = max(fraction, min(0.78, length(source_delta) / width))
    offset = times(direction, width * fraction / 2)
    return [sub(center, offset), add(center, offset)], almost_same


def fit_joint(root, elbow, target, upper, lower):
    """Two-link inverse kinematics, retaining the reference bend and endpoint."""
    end_vector = sub(target, root)
    axis = unit(end_vector, unit(sub(elbow, root)))
    reach = min(max(0.1, length(end_vector)), upper + lower)
    target = add(root, times(axis, reach))
    upper_visible = min(upper, max(0.32 * upper, distance(root, elbow)))
    lower_visible = min(lower, max(0.32 * lower, distance(elbow, target)))
    bend_extent = dot(sub(elbow, root), normal(axis))

    if abs(bend_extent) < 1.5:
        fraction = min(upper, max(reach - lower, reach * upper / (upper + lower)))
        return add(root, times(axis, fraction)), target

    if upper_visible + lower_visible < reach:
        short = reach - upper_visible - lower_visible
        room = upper + lower - upper_visible - lower_visible
        upper_visible += short * (upper - upper_visible) / room
        lower_visible = reach - upper_visible
    if abs(upper_visible - lower_visible) > reach:
        upper_visible = min(upper_visible, lower_visible + reach)
        lower_visible = min(lower_visible, upper_visible + reach)

    pivot = (upper_visible**2 + reach**2 - lower_visible**2) / (2 * reach)
    away = sqrt(max(0.0, upper_visible**2 - pivot**2))
    if bend_extent < 0:
        away = -away
    fitted = add(root, add(times(axis, pivot), times(normal(axis), away)))
    return fitted, target


def limb_shift(limb, root, other_root, overlap, ground, side):
    shift = times(sub(root, limb[0]), 0.72 if overlap else 0.15)
    end = limb[3] or limb[2]
    if end[1] < ground - HEAD_RADIUS * 0.32:
        return shift
    horizontal = shift[0]
    if overlap and abs(horizontal) < HEAD_RADIUS * 0.29:
        difference = root[0] - other_root[0]
        sign = (1 if difference > 0 else -1) if abs(difference) > 0.05 else (1 if side else -1)
        horizontal = HEAD_RADIUS * 0.29 * sign
    return (horizontal, 0.0)


def fit_limb(landmark, root, shift, dimensions, ground, facing, contact=None):
    _, joint, end, tip = landmark
    elbow = add(joint, shift)
    target = add(end, shift)
    tip_axis = unit(sub(tip, end)) if tip is not None else unit(sub(end, joint))
    tip_size = dimensions[-1]
    if tip is not None:
        extension = min(tip_size, max(tip_size * 0.42, distance(tip, end)))
    elif end[1] >= ground - HEAD_RADIUS * 0.48 and tip_axis[1] > 0.45:
        tip_axis = (facing, 0.0)
        extension = tip_size * 0.81
    else:
        extension = tip_size * 0.6

    if contact is not None:
        tip_axis = unit(sub(contact, target), tip_axis)
        target = sub(contact, times(tip_axis, extension))
    elbow, endpoint = fit_joint(root, elbow, target, dimensions[0], dimensions[1])
    return [root, elbow, endpoint, add(endpoint, times(tip_axis, extension))]


def foot_or_knee_contact(arm, original_legs, fitted_legs):
    _, _, wrist, palm = arm
    end = wrist if palm is None else palm
    possible = []
    for original, fitted in zip(original_legs, fitted_legs):
        for index in (1, 2, 3):
            candidate = original[index]
            if candidate is not None:
                possible.append((distance(end, candidate), fitted[index]))
    separation, point = min(possible, key=lambda item: item[0])
    return point if separation <= HEAD_RADIUS * 0.44 else None


def spatial_chain(projected, lengths):
    depth = 0.0
    chain = [[*projected[0], depth]]
    for a, b, size in zip(projected, projected[1:], lengths):
        depth += sqrt(max(0.0, size**2 - distance(a, b)**2))
        chain.append([*b, depth])
    return chain


def aligned_prop(prop, transform, head, arms, legs):
    points = [transform(point) for point in prop['points']]
    anchor = prop.get('anchor')
    if not anchor:
        return {**prop, 'points': points}

    left, right = min(p[0] for p in points), max(p[0] for p in points)
    top, bottom = min(p[1] for p in points), max(p[1] for p in points)
    middle = ((left + right) / 2, (top + bottom) / 2)
    if anchor[0] == 'head':
        contact = add(head, (0.0, HEAD_RADIUS + 1))
        support = max(limb[-1][1] for limb in arms + legs)
        height = bottom - top
        if height > 0 and support > contact[1] + height:
            stretch = min(1.7, (support - contact[1]) / height)
            points = [(x, top + (y - top) * stretch) for x, y in points]
        reference = (middle[0], top)
    else:
        part, side, joint, edge = anchor
        contact = (arms if part == 'arms' else legs)[side][joint]
        reference = {
            'left': (left, middle[1]), 'right': (right, middle[1]),
            'top': (middle[0], top), 'bottom': (middle[0], bottom),
        }[edge]
    offset = sub(contact, reference)
    return {**prop, 'points': [add(point, offset) for point in points]}


def fit_pose(pose):
    """Return one circular head, two complete chains per girdle and aligned props."""
    explicit = pose.get('explicit_landmarks', 'page' in pose)
    arm_landmarks = [landmarks(path, explicit) for path in pose['arms']]
    leg_landmarks = [landmarks(path, explicit) for path in pose['legs']]
    if len(arm_landmarks) != 2 or len(leg_landmarks) != 2:
        raise ValueError('A figure requires two arms and two legs')
    shoulder = midpoint(arm_landmarks[0][0], arm_landmarks[1][0])
    hip = midpoint(leg_landmarks[0][0], leg_landmarks[1][0])
    torso = clean_centerline(clean(pose['torso']), shoulder, hip)
    torso_size = path_length(torso)
    if torso_size <= 0.05:
        raise ValueError('A figure requires a nonzero torso')
    # One transform for landmarks and props keeps reference contacts registered.
    estimates = [torso_size / TORSO]
    reaches = []
    for family, lengths in ((arm_landmarks, ARMS), (leg_landmarks, LEGS)):
        for root, joint, end, _ in family:
            reach = sum(lengths[:2])
            estimates.append((distance(root, joint) + distance(joint, end)) / reach)
            reaches.append(distance(root, end) / reach)
    factor = min(TORSO / torso_size, 1.08 / median(estimates), 0.96 / max(0.01, *reaches))
    origin = shoulder

    def transform(point):
        return times(sub(point, origin), factor)

    torso = [transform(point) for point in torso]
    shoulder, hip = torso[0], torso[-1]
    arm_landmarks = [tuple(transform(p) if p is not None else None for p in arm) for arm in arm_landmarks]
    leg_landmarks = [tuple(transform(p) if p is not None else None for p in leg) for leg in leg_landmarks]
    back_axis = unit(sub(hip, shoulder))
    chest_cross = normal(unit(sub(torso[1], shoulder), back_axis))
    pelvis_cross = normal(unit(sub(hip, torso[-2]), back_axis))
    head_axis = unit(sub(transform(pose['head']), shoulder), times(back_axis, -1))
    head = add(shoulder, times(head_axis, HEAD_RADIUS + NECK))
    front = bool(pose.get('front'))
    shoulder_joints, overlap_arms = projection_pairs(arm_landmarks, shoulder, chest_cross, front, SHOULDERS)
    hip_joints, overlap_legs = projection_pairs(leg_landmarks, hip, pelvis_cross, front, HIPS)
    skeleton = [p for limb in arm_landmarks + leg_landmarks for p in limb if p is not None]
    ground = max(p[1] for p in skeleton)
    horizontal = median([p[0] for p in skeleton])
    facing = 1.0 if head[0] >= horizontal else -1.0

    legs = []
    for side, (limb, root) in enumerate(zip(leg_landmarks, hip_joints)):
        shift = limb_shift(limb, root, hip_joints[1 - side], overlap_legs, ground, side)
        toes = (-1.0 if limb[2][0] < hip[0] else 1.0) if front else facing
        legs.append(fit_limb(limb, root, shift, LEGS, ground, toes))
    arms = []
    for side, (limb, root) in enumerate(zip(arm_landmarks, shoulder_joints)):
        shift = limb_shift(limb, root, shoulder_joints[1 - side], overlap_arms, ground, side)
        contact = foot_or_knee_contact(limb, leg_landmarks, legs)
        arms.append(fit_limb(limb, root, shift, ARMS, ground, facing, contact))

    props = [
        aligned_prop(prop, transform, head, arms, legs)
        for prop in [*pose.get('props', []), *pose.get('extra', [])]
        if prop.get('points')
    ]

    # The spine's shortening is distributed evenly along its curved projection.
    projected_spine = path_length(torso)
    spine_lengths = [
        TORSO * distance(a, b) / projected_spine for a, b in zip(torso, torso[1:])
    ]
    return {
        'head': head,
        'head_radius': HEAD_RADIUS,
        'neck': [add(shoulder, times(head_axis, NECK)), shoulder],
        'torso': torso,
        'girdles': [shoulder_joints, hip_joints],
        'arms': arms,
        'legs': legs,
        'props': props,
        'front': front,
        'inspection': {
            'spine': spatial_chain(torso, spine_lengths),
            'neck': spatial_chain([shoulder, add(shoulder, times(head_axis, NECK))], (NECK,)),
            'girdles': [spatial_chain(joints, (size,)) for joints, size in
                        ((shoulder_joints, SHOULDERS), (hip_joints, HIPS))],
            'arms': [spatial_chain(arm, ARMS) for arm in arms],
            'legs': [spatial_chain(leg, LEGS) for leg in legs],
        },
    }
