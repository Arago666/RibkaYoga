import type { DrawingDocument } from './drawing';
import { drawElement, prepareDrawingImages } from './drawingGeometry';
import { canvasFile } from './imageTools';

export function paintDrawingDocument(target: HTMLCanvasElement, source: DrawingDocument, showPaper = false) {
  const ctx = target.getContext('2d');
  if (!ctx) throw new Error('Браузер не поддерживает рисование.');
  ctx.clearRect(0, 0, 1024, 1024);
  ctx.fillStyle = '#fff';
  ctx.fillRect(0, 0, 1024, 1024);
  if (source.paper && source.paper.style !== 'blank' && (showPaper || source.paper.print)) {
    ctx.save();
    ctx.globalAlpha = source.paper.opacity;
    ctx.strokeStyle = '#789483';
    ctx.lineWidth = 1;
    ctx.beginPath();
    for (let position = 32; position < 1024; position += 32) {
      ctx.moveTo(0, position);
      ctx.lineTo(1024, position);
      if (source.paper.style === 'grid') {
        ctx.moveTo(position, 0);
        ctx.lineTo(position, 1024);
      }
    }
    ctx.stroke();
    ctx.restore();
  }
  for (const element of source.elements) drawElement(ctx, element, source.smoothing);
}

export async function exportDrawingDocument(source: DrawingDocument, name: string): Promise<File> {
  await prepareDrawingImages(source.elements);
  const output = document.createElement('canvas');
  output.width = source.width;
  output.height = source.height;
  paintDrawingDocument(output, source);
  return canvasFile(output, name);
}
