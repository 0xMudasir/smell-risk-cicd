import { Component, OnInit, inject, signal } from '@angular/core';
import { DatePipe, DecimalPipe, PercentPipe } from '@angular/common';
import { ApiService } from '../core/api.service';
import { HistoryItem } from '../core/models';
import { RiskChipComponent } from './risk-chip.component';

// Latest rows of the PHP API's prediction history. The Predict page calls refresh()
// after each prediction.
@Component({
  selector: 'app-recent-predictions',
  standalone: true,
  imports: [DatePipe, DecimalPipe, PercentPipe, RiskChipComponent],
  template: `
    <section class="panel" aria-labelledby="recent-title">
      <h3 id="recent-title">Recent predictions</h3>
      @if (unavailable()) {
        <p class="t-muted">The history isn't available. It needs the PHP API.</p>
      } @else if (items() === null) {
        <div class="skeleton" style="height: 96px" aria-label="Loading recent predictions"></div>
      } @else if (items()!.length === 0) {
        <p class="t-muted">No predictions yet. Run one and it appears here.</p>
      } @else {
        <div class="scroll-x">
          <table>
            <thead><tr><th>Time</th><th>Risk</th><th class="num">Probability</th><th>Model version</th></tr></thead>
            <tbody>
              @for (p of items(); track p.id) {
                <tr>
                  <td>{{ p.created_at | date:'d MMM y, HH:mm:ss' }}</td>
                  @if (p.kind === 'single' && p.risk_tier) {
                    <td><app-risk-chip [tier]="p.risk_tier"/></td>
                    <td class="num">{{ p.probability | percent:'1.0-0' }}</td>
                  } @else {
                    <td colspan="2" class="t-muted">CSV file, {{ p.rows | number }} {{ p.rows === 1 ? 'row' : 'rows' }}</td>
                  }
                  <td>{{ p.model_version ?? 'n/a' }}</td>
                </tr>
              }
            </tbody>
          </table>
        </div>
      }
    </section>
  `,
  styles: [`
    :host { display: block; margin-top: 16px; }
    p { margin: 0; }
  `],
})
export class RecentPredictionsComponent implements OnInit {
  private api = inject(ApiService);
  readonly items = signal<HistoryItem[] | null>(null);
  readonly unavailable = signal(false);

  ngOnInit(): void { this.refresh(); }

  refresh(): void {
    this.api.history(10).subscribe({
      next: r => { this.items.set(r.items); this.unavailable.set(false); },
      error: () => this.unavailable.set(true),
    });
  }
}
