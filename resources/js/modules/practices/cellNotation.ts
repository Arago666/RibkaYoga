export const poseTransitions = ['→', '↔', '=', '/'] as const;
export const poseMarks = ['S', '★', 'СВ*'] as const;
export type PoseTransition = (typeof poseTransitions)[number];
export type PoseMark = (typeof poseMarks)[number];

// Only standalone tokens have a special meaning. Keep punctuation in ordinary captions.
export function splitCellNote(note: string | null | undefined) {
  const transitions: PoseTransition[] = [];
  const marks: PoseMark[] = [];
  let caption = '';
  const parts = (note ?? '').split(/(\s*[·;\n]+\s*)/);
  for (let i = 0; i < parts.length; i += 2) {
    const text = parts[i].trim();
    const transition = poseTransitions.find((symbol) => symbol === text);
    const mark = poseMarks.find((symbol) => symbol === text);
    if (transition) {
      if (!transitions.includes(transition)) transitions.push(transition);
    } else if (mark) {
      if (!marks.includes(mark)) marks.push(mark);
    } else if (text) caption += (caption ? parts[i - 1] : '') + text;
  }
  return { caption: transitions.length || marks.length ? caption : (note ?? ''), transitions, marks };
}

export function noteFits(note: string | null) {
  return !note || Array.from(note).length <= 160;
}

export function joinCellNote(
  caption: string,
  transitions: readonly PoseTransition[],
  marks: readonly PoseMark[],
) {
  const parts = [caption.trim(), ...marks, ...transitions].filter(Boolean);
  const note = parts.join(' · ') || null;
  return noteFits(note) ? note : parts.join('·');
}

// The transition belongs to the slot, whereas the caption and marks travel with the pose.
export function noteAtPosition(position: string | null, incoming: string | null = null) {
  const { transitions } = splitCellNote(position);
  const pose = splitCellNote(incoming);
  if (transitions.join('') === pose.transitions.join('')) return incoming;
  return joinCellNote(pose.caption, transitions, pose.marks);
}
