export const poseTransitions = ['→', '↔', '=', '/'] as const;
export type PoseTransition = (typeof poseTransitions)[number];

export function splitCellNote(note: string | null | undefined) {
  const transitions: PoseTransition[] = [];
  const caption: string[] = [];
  for (const part of note?.split(/[·\n]+/) ?? []) {
    const text = part.trim();
    const transition = poseTransitions.find((symbol) => symbol === text);
    if (transition) transitions.push(transition);
    else if (text) caption.push(text);
  }
  return { caption: transitions.length ? caption.join(' · ') : (note ?? ''), transitions };
}

export function joinCellNote(caption: string, transitions: readonly PoseTransition[]) {
  const symbols = transitions.join(' · ');
  const availableLength = symbols ? Math.max(0, 157 - symbols.length) : 160;
  return [caption.trim().slice(0, availableLength).trimEnd(), symbols].filter(Boolean).join(' · ') || null;
}
