import { IccDatePipe, TranslatePipe } from 'icc-sdk';
import { HttpClient } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { UiButton, UiCard, UiCardHeader, UiTextField } from 'ic-angular-uikit';

interface Greeting {
  readonly id: string;
  readonly message: string;
  readonly author: string;
  readonly createdAt: string;
}

/** API du plugin : toujours sous /api/ext/{id}, protégée par la session de l'utilisateur connecté. */
const API = '/api/ext/imperium.hello/greetings';

@Component({
  selector: 'hello-greetings',
  imports: [TranslatePipe, IccDatePipe, ReactiveFormsModule, UiCard, UiCardHeader, UiTextField, UiButton],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <h1>{{ 'Salutations' | t }}</h1>
    <p>{{ 'Plugin d’exemple : une entité, une migration, une API et une page Angular chargée à la demande.' | t }}</p>

    @if (canCreate()) {
      <form class="form" [formGroup]="form" (ngSubmit)="send()">
        <ui-text-field [label]="'Votre message' | t" formControlName="message" [maxLength]="140" />
        <button uiButton type="submit" [disabled]="form.invalid">{{ 'Saluer le clan' | t }}</button>
      </form>
    }

    <div class="list">
      @for (greeting of greetings(); track greeting.id) {
        <ui-card appearance="outlined">
          <strong uiCardHeader>{{ greeting.author }} <small class="muted">· {{ greeting.createdAt | iccDate: 'short' }}</small></strong>
          {{ greeting.message }}
        </ui-card>
      } @empty {
        <p>{{ 'Personne n’a encore salué le clan.' | t }}</p>
      }
    </div>
  `,
  styles: `
    .form { display: flex; gap: 1rem; align-items: end; flex-wrap: wrap; margin-block: 1rem; }
    .form ui-text-field { flex: 1 1 20rem; }
    .list { display: grid; gap: 0.75rem; }
    .muted { font-weight: normal; opacity: 0.75; }
  `,
})
export class Greetings {
  // HttpClient de l'hôte (Angular partagé en singleton) : cookie de session, XSRF et redirection 401 inclus.
  private readonly http = inject(HttpClient);

  protected readonly greetings = signal<Greeting[]>([]);
  protected readonly form = new FormGroup({
    message: new FormControl('', { nonNullable: true, validators: [Validators.required, Validators.maxLength(140)] }),
  });

  /** Ergonomie : l'API refuse de toute façon (403) sans le droit imperium.hello.greetings.create. */
  protected readonly canCreate = signal(false);

  constructor() {
    this.http
      .get<{ user: { permissions: string[] } | null }>('/api/session')
      .subscribe((s) => this.canCreate.set(s.user?.permissions.includes('imperium.hello.greetings.create') ?? false));
    this.load();
  }

  protected send(): void {
    this.http.post<Greeting>(API, this.form.getRawValue()).subscribe(() => {
      this.form.reset();
      this.load();
    });
  }

  private load(): void {
    this.http.get<Greeting[]>(API).subscribe((list) => this.greetings.set(list));
  }
}
