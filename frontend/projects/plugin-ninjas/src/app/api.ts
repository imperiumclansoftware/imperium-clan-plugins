import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';

export const DOMAIN = 'imperium.ninjas';
const API = '/api/ext/imperium.ninjas';

export interface NinjasStatus {
  readonly configured: boolean;
  readonly usage: { readonly month: string; readonly used: number; readonly limit: number; readonly hourLimit: number };
  /** Mention exigée par l'offre gratuite d'API Ninjas. */
  readonly attribution: { readonly text: string; readonly url: string };
}

export interface Quote {
  readonly quote: string;
  readonly author: string;
  readonly work?: string;
}

/** Contenus « du jour » ou au hasard (champs selon le type). */
export type DailyKind = 'facts' | 'jokes' | 'riddles' | 'trivia' | 'advice' | 'history';
export interface DailyItem {
  readonly fact?: string;
  readonly joke?: string;
  readonly advice?: string;
  readonly title?: string;
  readonly question?: string;
  readonly answer?: string;
  readonly category?: string;
  readonly year?: number | string;
  readonly event?: string;
}

export interface Place {
  readonly name: string;
  readonly latitude: number;
  readonly longitude: number;
  readonly country?: string;
  readonly state?: string;
  readonly admin1_name?: string;
  readonly timezone?: string;
}

export interface Weather {
  readonly temp: number;
  readonly feels_like: number;
  readonly humidity: number;
  readonly min_temp: number;
  readonly max_temp: number;
  readonly wind_speed: number;
  readonly sunrise?: number;
  readonly sunset?: number;
  readonly weather?: string;
  readonly is_day?: boolean | number;
  readonly timestamp?: number;
}

export interface ExchangeRate {
  readonly currency_pair: string;
  readonly exchange_rate: number;
  readonly timestamp: number;
}

export interface Conversion {
  readonly old_amount: number;
  readonly old_currency: string;
  readonly new_amount: number;
  readonly new_currency: string;
}

/**
 * API du plugin de service (HttpClient de l'hôte : session, XSRF et redirection 401 inclus). La clé API Ninjas reste
 * sur le serveur ; chaque appel de données consomme le quota du compte (offre gratuite : 3 000 par mois).
 */
@Injectable({ providedIn: 'root' })
export class NinjasApi {
  private readonly http = inject(HttpClient);

  status(): Observable<NinjasStatus> {
    return this.http.get<NinjasStatus>(`${API}/status`);
  }

  quote(random: boolean): Observable<Quote> {
    return this.http.get<Quote>(`${API}/quotes/${random ? 'random' : 'today'}`);
  }

  daily(kind: DailyKind, random: boolean): Observable<DailyItem> {
    return this.http.get<DailyItem>(`${API}/${kind}/${random ? 'random' : 'today'}`);
  }

  geocode(city: string, country = ''): Observable<readonly Place[]> {
    return this.http.get<readonly Place[]>(`${API}/geocoding`, { params: { city, country } });
  }

  weather(lat: number, lon: number): Observable<Weather> {
    return this.http.get<Weather>(`${API}/weather`, { params: { lat, lon } });
  }

  forecast(lat: number, lon: number): Observable<readonly Weather[]> {
    return this.http.get<readonly Weather[]>(`${API}/weather/forecast`, { params: { lat, lon } });
  }

  exchangeRate(from: string, to: string): Observable<ExchangeRate> {
    return this.http.get<ExchangeRate>(`${API}/exchange-rate`, { params: { from, to } });
  }

  convert(from: string, to: string, amount: number): Observable<Conversion> {
    return this.http.get<Conversion>(`${API}/convert`, { params: { from, to, amount } });
  }
}

/** Message d'erreur de l'API du plugin (déjà traduit par le serveur), sinon le message de repli donné. */
export function errorMessage(error: unknown, fallback: string): string {
  const body: unknown = error instanceof HttpErrorResponse ? error.error : null;
  return typeof body === 'object' && body !== null && typeof (body as { error?: unknown }).error === 'string' ? (body as { error: string }).error : fallback;
}
