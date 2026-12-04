export interface NotificationRecord {
  id: number;
  category: string;
  category_label: string;
  event: string;
  title: string;
  body: string | null;
  reference: string | null;
  action_path: string | null;
  action_label: string | null;
  subject_type: string | null;
  subject_id: number | null;
  status: string | null;
  event_at: string | null;
  read_at: string | null;
  created_at: string | null;
  customer?: { id: number; name: string; email: string | null; phone: string | null } | null;
  can_delete?: boolean;
  detail_url?: string;
}

export interface NotificationListResponse {
  notifications: NotificationRecord[];
  unread_count: number;
  meta?: { current_page: number; last_page: number; per_page: number; total: number };
}
