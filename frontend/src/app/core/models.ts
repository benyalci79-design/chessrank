export type Lang = 'en' | 'tr' | 'es';

export type BoardColor = 'white' | 'black';
export type ColorChoice = BoardColor | 'random';
export type TimeControl = 'untimed' | '10m' | '3m';
export type GameResult = 'win' | 'loss' | 'draw';
export type EndReason = 'checkmate' | 'resign' | 'stalemate' | 'draw' | 'timeout';

export interface User {
  id: number;
  username: string;
  email: string;
  rank_tier: number;
  points: number;
  rank_name_key: string;
  rank_threshold: number;
  rank_progress: number;
  next_rank_threshold: number | null;
  points_to_next: number;
  rank_maxed: boolean;
  is_max_rank: boolean;
  created_at: string;
}

export interface RankInfo {
  tier: number;
  name_key: string;
  points: number;
  threshold: number;
  progress: number;
  progress_percent: number;
  next_tier: number | null;
  next_threshold: number | null;
  points_to_next: number;
  is_max_rank: boolean;
  maxed: boolean;
}

export interface AuthResponse {
  token: string;
  user: User;
}

export interface MeResponse {
  user: User;
  rank: RankInfo;
  thresholds: number[];
  rank_names: string[];
}

export interface MatchRecord {
  id: number;
  bot_level: number;
  player_color: BoardColor;
  time_control: TimeControl;
  increment_seconds: number;
  result: GameResult;
  end_reason: EndReason;
  points_delta: number;
  rank_before: number;
  rank_after: number;
  moves_count: number;
  created_at: string;
}

export interface MatchesResponse {
  matches: MatchRecord[];
}

export interface MatchSubmission {
  bot_level: number;
  player_color: BoardColor;
  time_control: TimeControl;
  increment_seconds: number;
  result: GameResult;
  end_reason: EndReason;
  pgn: string;
}

export interface MatchResponse {
  match: MatchRecord;
  user: User;
  points_delta: number;
  rank_event: 'rank_up' | null;
  rank_up_to: number | null;
  ranks_gained: number;
}

export interface GameConfig {
  color: ColorChoice;
  botLevel: number;
  timeControl: TimeControl;
  increment: number;
}

export interface ApiErrorBody {
  error?: {
    code?: string;
    message?: string;
  };
}
