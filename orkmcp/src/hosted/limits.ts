/** Counts per minute, in memory: this server runs as one process. */
export class Limits {
  #minute = 0;
  readonly #counts = new Map<string, number>();

  /** Seconds to wait, or 0 when the call may go ahead. */
  hit(key: string, perMinute: number): number {
    const minute = Math.floor(Date.now() / 60_000);
    if (minute !== this.#minute) {
      this.#minute = minute;
      this.#counts.clear();
    }
    const count = (this.#counts.get(key) ?? 0) + 1;
    this.#counts.set(key, count);
    return count > perMinute ? 60 - Math.floor((Date.now() / 1000) % 60) : 0;
  }
}
