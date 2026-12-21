import { partBytes } from './upload-plan';

/** What to compare a picked file with, and what came of it (file-check.ts). */

export interface FileCheckPlan {
    partSize: number;
    /** Stored parts, each with the hex MD5 storage recorded for it. */
    parts: { part: number; md5: string }[];
    /** The hex SHA-256 the file was declared with, or null when it was not. */
    sha256: string | null;
}

export interface FileCheckResult {
    /** Parts whose stored bytes are not this file's. */
    mismatched: number[];
    /** False only when a declared sha256 is not this file's. */
    sha256Matches: boolean;
}

/** The bytes a check will read, for its progress. */
export function checkBytes(fileBytes: number, plan: FileCheckPlan): number {
    return plan.sha256 !== null
        ? fileBytes
        : [...new Set(plan.parts.map(({ part }) => part))].reduce(
              (sum, part) => sum + partBytes(fileBytes, plan.partSize, part),
              0,
          );
}
