import { Injectable, computed, inject, signal } from '@angular/core';
import { HttpErrorResponse } from '@angular/common/http';
import { ApiService } from './api.service';
import { Health } from './models';

// Polls /api/health every 30s and exposes an 'online' signal for the top bar.
@Injectable({ providedIn: 'root' })
export class HealthService {
  private api = inject(ApiService);
  readonly online = signal<boolean | null>(null); // null = unknown/checking
  private readonly health = signal<Health | null>(null);

  // Short text in the status pill.
  readonly label = computed(() => {
    if (this.online() === null) return 'API checking';
    if (this.online()) return 'API online';
    return this.health() ? 'ML service offline' : 'API offline';
  });

  // Full sentence for its tooltip and aria-label, e.g. "API online, ML service offline".
  readonly summary = computed(() => {
    if (this.online() === null) return 'Checking the API';
    const h = this.health();
    if (!h) return 'API offline';
    return `API online, ML service ${h.model_loaded ? 'online' : 'offline'}`;
  });
  private started = false;

  start(): void {
    if (this.started) return;
    this.started = true;
    this.check();
    setInterval(() => this.check(), 30_000);
  }

  check(): void {
    this.api.health().subscribe({
      next: (h) => this.set(h),
      // With the ML service down, the PHP API answers 503 and still sends its health body.
      error: (e: HttpErrorResponse) => this.set(typeof e.error?.model_loaded === 'boolean' ? e.error : null),
    });
  }

  private set(h: Health | null): void {
    this.health.set(h);
    this.online.set(h?.model_loaded === true);
  }
}
