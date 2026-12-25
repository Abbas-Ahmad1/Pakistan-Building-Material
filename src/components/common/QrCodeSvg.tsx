import React, { useMemo } from 'react';
import { encodeQrMatrix } from '../../utils/qrCode';

interface QrCodeSvgProps {
  value: string;
  size?: number;
  className?: string;
  label?: string;
}

/**
 * Real scannable QR code (byte mode, ECC level M — see utils/qrCode).
 * Renders nothing if the value cannot be encoded, rather than showing
 * a decorative pattern a scanner would reject.
 */
export const QrCodeSvg: React.FC<QrCodeSvgProps> = ({
  value,
  size = 72,
  className = '',
  label,
}) => {
  const matrix = useMemo(() => encodeQrMatrix(String(value || '').trim()), [value]);
  if (!matrix) return null;

  const quiet = 4; // modules of white margin scanners require
  const total = matrix.length + quiet * 2;
  const moduleSize = size / total;

  return (
    <div className={`inline-flex flex-col items-center select-none ${className}`}>
      <svg
        width={size}
        height={size}
        viewBox={`0 0 ${size} ${size}`}
        style={{ shapeRendering: 'crispEdges' }}
        className="bg-white rounded-xs border border-stone-300"
        role="img"
        aria-label={label ? `QR code: ${label}` : 'QR code'}
      >
        <rect width={size} height={size} fill="#ffffff" />
        {matrix.map((row, r) =>
          row.map((filled, c) =>
            filled ? (
              <rect
                key={`${r}-${c}`}
                x={(c + quiet) * moduleSize}
                y={(r + quiet) * moduleSize}
                width={moduleSize}
                height={moduleSize}
                fill="#000000"
              />
            ) : null
          )
        )}
      </svg>
      {label && (
        <span className="text-[9px] font-mono text-stone-600 mt-0.5 font-bold">
          {label}
        </span>
      )}
    </div>
  );
};
