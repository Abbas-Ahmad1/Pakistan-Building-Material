/**
 * Minimal real QR Code encoder (ISO/IEC 18004), written for this project
 * so receipts carry a genuinely scannable code without adding a runtime
 * dependency. Byte mode, error-correction level M, versions 1-10
 * (up to 213 UTF-8 bytes — far more than an invoice reference needs).
 *
 * Returns the module matrix (true = dark) WITHOUT quiet zone; callers
 * must render at least 4 modules of white margin around it.
 * Returns null when the value is empty or too long for version 10-M.
 */

// [ecCodewordsPerBlock, [[blockCount, dataCodewordsPerBlock], ...]]
const ECC_M_TABLE: Record<number, [number, [number, number][]]> = {
  1: [10, [[1, 16]]],
  2: [16, [[1, 28]]],
  3: [26, [[1, 44]]],
  4: [18, [[2, 32]]],
  5: [24, [[2, 43]]],
  6: [16, [[4, 27]]],
  7: [18, [[4, 31]]],
  8: [22, [[2, 38], [2, 39]]],
  9: [22, [[3, 36], [2, 37]]],
  10: [26, [[4, 43], [1, 44]]],
};

const ALIGNMENT_CENTERS: Record<number, number[]> = {
  1: [],
  2: [6, 18],
  3: [6, 22],
  4: [6, 26],
  5: [6, 30],
  6: [6, 34],
  7: [6, 22, 38],
  8: [6, 24, 42],
  9: [6, 26, 46],
  10: [6, 28, 50],
};

const REMAINDER_BITS: Record<number, number> = {
  1: 0, 2: 7, 3: 7, 4: 7, 5: 7, 6: 7, 7: 0, 8: 0, 9: 0, 10: 0,
};

// ---- GF(256) arithmetic for Reed-Solomon (primitive polynomial 0x11d) ----
const GF_EXP = new Array<number>(512);
const GF_LOG = new Array<number>(256);
{
  let x = 1;
  for (let i = 0; i < 255; i++) {
    GF_EXP[i] = x;
    GF_LOG[x] = i;
    x <<= 1;
    if (x & 0x100) x ^= 0x11d;
  }
  for (let i = 255; i < 512; i++) GF_EXP[i] = GF_EXP[i - 255];
}
const gfMul = (a: number, b: number): number =>
  a === 0 || b === 0 ? 0 : GF_EXP[GF_LOG[a] + GF_LOG[b]];

function reedSolomonDivisor(degree: number): number[] {
  const result = new Array<number>(degree).fill(0);
  result[degree - 1] = 1;
  let root = 1;
  for (let i = 0; i < degree; i++) {
    for (let j = 0; j < result.length; j++) {
      result[j] = gfMul(result[j], root);
      if (j + 1 < result.length) result[j] ^= result[j + 1];
    }
    root = gfMul(root, 0x02);
  }
  return result;
}

function reedSolomonRemainder(data: number[], divisor: number[]): number[] {
  const result = new Array<number>(divisor.length).fill(0);
  for (const byte of data) {
    const factor = byte ^ result.shift()!;
    result.push(0);
    for (let i = 0; i < divisor.length; i++) {
      result[i] ^= gfMul(divisor[i], factor);
    }
  }
  return result;
}

// ---- Bit stream ----
class BitBuffer {
  bits: number[] = [];
  push(value: number, length: number): void {
    for (let i = length - 1; i >= 0; i--) this.bits.push((value >>> i) & 1);
  }
}

function dataCapacityCodewords(version: number): number {
  return ECC_M_TABLE[version][1].reduce((sum, [count, len]) => sum + count * len, 0);
}

function encodeDataCodewords(bytes: number[], version: number): number[] {
  const capacityBits = dataCapacityCodewords(version) * 8;
  const bb = new BitBuffer();
  bb.push(0b0100, 4); // byte mode
  bb.push(bytes.length, version <= 9 ? 8 : 16);
  for (const b of bytes) bb.push(b, 8);
  // Terminator + pad to byte boundary + pad bytes 0xEC 0x11 alternating.
  bb.push(0, Math.min(4, capacityBits - bb.bits.length));
  bb.push(0, (8 - (bb.bits.length % 8)) % 8);
  for (let pad = 0xec; bb.bits.length < capacityBits; pad ^= 0xec ^ 0x11) {
    bb.push(pad, 8);
  }
  const codewords: number[] = [];
  for (let i = 0; i < bb.bits.length; i += 8) {
    let byte = 0;
    for (let j = 0; j < 8; j++) byte = (byte << 1) | bb.bits[i + j];
    codewords.push(byte);
  }
  return codewords;
}

function interleaveWithEcc(data: number[], version: number): number[] {
  const [ecPerBlock, groups] = ECC_M_TABLE[version];
  const divisor = reedSolomonDivisor(ecPerBlock);
  const blocks: { data: number[]; ecc: number[] }[] = [];
  let offset = 0;
  for (const [count, len] of groups) {
    for (let i = 0; i < count; i++) {
      const blockData = data.slice(offset, offset + len);
      offset += len;
      blocks.push({ data: blockData, ecc: reedSolomonRemainder(blockData, divisor) });
    }
  }
  const result: number[] = [];
  const maxDataLen = Math.max(...blocks.map((b) => b.data.length));
  for (let i = 0; i < maxDataLen; i++) {
    for (const block of blocks) if (i < block.data.length) result.push(block.data[i]);
  }
  for (let i = 0; i < ecPerBlock; i++) {
    for (const block of blocks) result.push(block.ecc[i]);
  }
  return result;
}

// ---- Matrix construction ----
const MASK_FUNCTIONS: ((r: number, c: number) => boolean)[] = [
  (r, c) => (r + c) % 2 === 0,
  (r) => r % 2 === 0,
  (_r, c) => c % 3 === 0,
  (r, c) => (r + c) % 3 === 0,
  (r, c) => (Math.floor(r / 2) + Math.floor(c / 3)) % 2 === 0,
  (r, c) => ((r * c) % 2) + ((r * c) % 3) === 0,
  (r, c) => (((r * c) % 2) + ((r * c) % 3)) % 2 === 0,
  (r, c) => (((r + c) % 2) + ((r * c) % 3)) % 2 === 0,
];

function formatBits(mask: number): number {
  // ECC level M indicator = 0b00; 5 data bits + 10 BCH bits, XOR mask.
  const data = mask; // (0b00 << 3) | mask
  let rem = data;
  for (let i = 0; i < 10; i++) rem = (rem << 1) ^ ((rem >>> 9) * 0x537);
  return (((data << 10) | rem) ^ 0x5412) & 0x7fff;
}

function versionBits(version: number): number {
  let rem = version;
  for (let i = 0; i < 12; i++) rem = (rem << 1) ^ ((rem >>> 11) * 0x1f25);
  return ((version << 12) | rem) & 0x3ffff;
}

function buildMatrix(version: number, codewords: number[], mask: number): boolean[][] {
  const size = version * 4 + 17;
  const modules: (boolean | null)[][] = Array.from({ length: size }, () =>
    new Array<boolean | null>(size).fill(null)
  );
  const set = (r: number, c: number, dark: boolean) => {
    if (r >= 0 && r < size && c >= 0 && c < size) modules[r][c] = dark;
  };

  // Timing patterns (drawn first; finder patterns overwrite the ends).
  for (let i = 0; i < size; i++) {
    set(6, i, i % 2 === 0);
    set(i, 6, i % 2 === 0);
  }

  // Finder patterns with separators.
  const finder = (top: number, left: number) => {
    for (let dr = -1; dr <= 7; dr++) {
      for (let dc = -1; dc <= 7; dc++) {
        const inRing =
          (dr >= 0 && dr <= 6 && (dc === 0 || dc === 6)) ||
          (dc >= 0 && dc <= 6 && (dr === 0 || dr === 6));
        const inCore = dr >= 2 && dr <= 4 && dc >= 2 && dc <= 4;
        set(top + dr, left + dc, inRing || inCore);
      }
    }
  };
  finder(0, 0);
  finder(0, size - 7);
  finder(size - 7, 0);

  // Alignment patterns (skip the three that would overlap finders).
  const centers = ALIGNMENT_CENTERS[version];
  for (const r of centers) {
    for (const c of centers) {
      const overlapsFinder =
        (r <= 8 && c <= 8) || (r <= 8 && c >= size - 9) || (r >= size - 9 && c <= 8);
      if (overlapsFinder) continue;
      for (let dr = -2; dr <= 2; dr++) {
        for (let dc = -2; dc <= 2; dc++) {
          set(r + dr, c + dc, Math.max(Math.abs(dr), Math.abs(dc)) !== 1);
        }
      }
    }
  }

  // Reserve format-information cells (filled after masking) and the
  // always-dark module.
  for (let i = 0; i < 9; i++) {
    if (modules[8][i] === null) modules[8][i] = false;
    if (modules[i][8] === null) modules[i][8] = false;
  }
  for (let i = 0; i < 8; i++) {
    modules[8][size - 1 - i] = false;
    modules[size - 1 - i][8] = false;
  }
  modules[size - 8][8] = true; // dark module

  // Version information (versions >= 7): 6x3 blocks bottom-left/top-right.
  if (version >= 7) {
    const bits = versionBits(version);
    for (let i = 0; i < 18; i++) {
      const dark = ((bits >>> i) & 1) === 1;
      modules[Math.floor(i / 3)][size - 11 + (i % 3)] = dark;
      modules[size - 11 + (i % 3)][Math.floor(i / 3)] = dark;
    }
  }

  // Data placement: two-column zigzag from bottom-right, skipping
  // column 6, applying the mask to data modules only.
  const totalBits = codewords.length * 8 + REMAINDER_BITS[version];
  let bitIndex = 0;
  const nextBit = (): boolean => {
    if (bitIndex >= codewords.length * 8) return false; // remainder bits = 0
    const bit = ((codewords[Math.floor(bitIndex / 8)] >>> (7 - (bitIndex % 8))) & 1) === 1;
    bitIndex++;
    return bit;
  };
  let upward = true;
  for (let col = size - 1; col > 0; col -= 2) {
    if (col === 6) col = 5;
    for (let i = 0; i < size; i++) {
      const row = upward ? size - 1 - i : i;
      for (const c of [col, col - 1]) {
        if (modules[row][c] === null) {
          let dark = bitIndex < totalBits ? nextBit() : false;
          if (MASK_FUNCTIONS[mask](row, c)) dark = !dark;
          modules[row][c] = dark;
        }
      }
    }
    upward = !upward;
  }

  // Format information for the chosen mask.
  const fmt = formatBits(mask);
  const fmtBit = (i: number) => ((fmt >>> i) & 1) === 1;
  // First copy wraps the top-left finder: bits 0-5 down column 8,
  // bits 6-8 around the corner, bits 9-14 along row 8.
  for (let i = 0; i <= 5; i++) modules[i][8] = fmtBit(i);
  modules[7][8] = fmtBit(6);
  modules[8][8] = fmtBit(7);
  modules[8][7] = fmtBit(8);
  for (let i = 9; i < 15; i++) modules[8][14 - i] = fmtBit(i);
  // Second copy: bits 0-7 along row 8 at the top-right, bits 8-14
  // down column 8 at the bottom-left.
  for (let i = 0; i < 8; i++) modules[8][size - 1 - i] = fmtBit(i);
  for (let i = 8; i < 15; i++) modules[size - 15 + i][8] = fmtBit(i);
  modules[size - 8][8] = true;

  return modules.map((row) => row.map((cell) => cell === true));
}

// Simplified ISO penalty score, used only to pick the best mask.
function penaltyScore(m: boolean[][]): number {
  const size = m.length;
  let score = 0;
  const lines: boolean[][] = [...m];
  for (let c = 0; c < size; c++) lines.push(m.map((row) => row[c]));
  for (const line of lines) {
    let runColor = line[0];
    let runLen = 1;
    for (let i = 1; i <= size; i++) {
      if (i < size && line[i] === runColor) {
        runLen++;
      } else {
        if (runLen >= 5) score += 3 + (runLen - 5);
        runColor = line[i];
        runLen = 1;
      }
    }
  }
  for (let r = 0; r < size - 1; r++) {
    for (let c = 0; c < size - 1; c++) {
      if (m[r][c] === m[r][c + 1] && m[r][c] === m[r + 1][c] && m[r][c] === m[r + 1][c + 1]) {
        score += 3;
      }
    }
  }
  const dark = m.flat().filter(Boolean).length;
  const percent = (dark * 100) / (size * size);
  score += Math.floor(Math.abs(percent - 50) / 5) * 10;
  return score;
}

/**
 * Encode a string as a QR module matrix (true = dark), no quiet zone.
 * Returns null for empty input or input over version 10-M capacity.
 */
export function encodeQrMatrix(value: string): boolean[][] | null {
  const text = String(value ?? '');
  if (!text) return null;
  const bytes = Array.from(new TextEncoder().encode(text));

  let version = 0;
  for (let v = 1; v <= 10; v++) {
    const headerBits = 4 + (v <= 9 ? 8 : 16);
    if (headerBits + bytes.length * 8 <= dataCapacityCodewords(v) * 8) {
      version = v;
      break;
    }
  }
  if (version === 0) return null;

  const codewords = interleaveWithEcc(encodeDataCodewords(bytes, version), version);
  let best: boolean[][] | null = null;
  let bestScore = Infinity;
  for (let mask = 0; mask < 8; mask++) {
    const matrix = buildMatrix(version, codewords, mask);
    const score = penaltyScore(matrix);
    if (score < bestScore) {
      bestScore = score;
      best = matrix;
    }
  }
  return best;
}
