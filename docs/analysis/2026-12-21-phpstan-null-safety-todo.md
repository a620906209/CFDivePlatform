# PHPStan level 8：baseline 中的 null 安全待辦

- 日期：2026-12-21
- 基準：master `8990b89`（#97 合併後）；行號以此版本為準，修改後會位移
- 來源：`phpstan-baseline.neon` 中 identifier 為 `property.nonObject`、`method.nonObject` 的項目，共 **108 筆、231 處**
- 範圍：只列「對可能為 null 的值存取屬性或呼叫方法」；baseline 其餘 379 筆（缺型別宣告等）不在本文件

## 總覽

| 類別 | 筆數 | 處數 | 實際風險 | 優先 |
|------|------|------|---------|------|
| C. `hasOne` profile 可能不存在 | 25 | 27 | **中**：帳號缺 profile 時直接 500 | P1 |
| A. 登入者 `User\|null` | 35 | 125 | 低：路由已掛 `auth:sanctum` | P2 |
| B. `belongsTo` 關聯鏈 | 41 | 70 | 極低：外鍵皆 `NOT NULL` + `cascadeOnDelete` | P3 |
| D. 聚合查詢 `first()` | 4 | 6 | 極低：聚合查詢一定回傳一列 | P3 |
| E. 時間欄位 `Carbon\|null` | 3 | 3 | 極低：timestamps 由 Eloquent 寫入 | P3 |

建議順序：先做 C（有真實 500 的可能），A 可以在碰到該 Controller 時順手修，B／D／E 等重構 Service（M1／M2）時一起收斂即可，不必單獨開 PR。

每修完一批，用 `--generate-baseline` 重新產生 baseline，並確認 diff 只有減少（見 CLAUDE.md「驗證指令」）。

---

## C. `hasOne` profile 可能不存在（P1）

`User::providerProfile()`、`adminProfile()` 是 `hasOne`，資料表中沒有對應列時回傳 null。S3（`remove-password-hash-exposure`）已確認系統中可能存在沒有 profile 的帳號，因此以下位置在該情況下會 500：

| 位置 | 端點 | 情境 |
|------|------|------|
| `AuthController.php:753-795` | `PUT /api/provider/profile` | provider 沒有 `provider_profiles` 列時，更新任何 profile 欄位都會 500 |
| `AuthController.php:1001-1008` | `PUT /api/admin/profile` | admin 帶 `position`／`department` 且沒有 `admin_profiles` 列 |
| `ProviderVerificationController.php:19-25` | `GET /api/provider/verification` | provider 沒有 profile |
| `ProviderVerificationController.php:82-105` | `POST /api/provider/verification/submit` | 同上 |
| `AdminVerificationController.php:32-34` | admin 審核列表 | **任一** provider 缺 profile，整個列表都會 500（`map()` 內存取） |

**動工前先確認**：正式資料有沒有缺 profile 的帳號。請在 VPS 執行以下唯讀 SQL：

```sql
SELECT u.role, COUNT(*) AS missing
FROM users u
LEFT JOIN provider_profiles p ON p.user_id = u.id
LEFT JOIN admin_profiles a ON a.user_id = u.id
WHERE (u.role = 'provider' AND p.id IS NULL)
   OR (u.role = 'admin' AND a.id IS NULL)
GROUP BY u.role;
```

**修法選項**（需要決定）：

1. 讀取時用 `firstOrCreate` 或 `withDefault()` 補上空的 profile。
2. 缺 profile 時回 404／422，由前端引導補資料。
3. 註冊流程保證一定建立 profile，再加一個 migration 補齊既有缺漏的資料。這是資料修補，依 CLAUDE.md 需要獨立的規劃 PR。

每個位置都要補 Feature 測試：建立沒有 profile 的帳號、呼叫端點，斷言不是 500。

---

## A. 登入者 `User|null`（P2）

`$request->user()`、`auth()->user()` 的回傳型別是 `User|null`。路由已掛 `auth:sanctum`，所以實際上不會是 null，只是靜態分析不知道。

| 檔案 | 處數 |
|------|------|
| `AuthController.php` | 約 65（大多是 `role`、`password`、`currentAccessToken()`、`load()`、`save()`） |
| `BookingMessageController.php` | 11 |
| `ProviderVerificationController.php` | 9 |
| `ReviewController.php` | 5 |
| `NotificationController.php` | 6 |
| `MemberBookingController.php` | 6 |
| `ProviderBookingController.php` | 2 |
| `ScheduleController.php` | 5 |
| `CourseImageController.php` | 2 |
| `SocialAuthController.php` | 2（`:62`、`:122`，見下方說明） |
| `AdminOfferController`、`AdminStatsController`、`AdminUserController` | 各 1 |

**修法**：照 CLAUDE.md 的寫法，在方法開頭收窄一次型別：

```php
$user = $request->user();
abort_if($user === null, 401);
```

`AuthController` 內同一個方法多次呼叫 `$request->user()` 的情況，改成只取一次。

**例外：`SocialAuthController.php:62`、`:122`** 不是登入者，而是 `$socialAccount->user`（`belongsTo`）。綁定的使用者被刪除時，`social_accounts` 會 cascade 刪除，因此不會發生；在 S2（方案 A）改寫 callback 時一併處理即可。

---

## B. `belongsTo` 關聯鏈（P3）

例如 `$booking->schedule->divingOffer->title`。Larastan 把 `belongsTo` 的結果視為可能是 null，但相關外鍵都是 `NOT NULL` 加上 `cascadeOnDelete`：

- `bookings.schedule_id` → `course_schedules`
- `course_schedules.diving_offer_id` → `diving_offers`
- `course_schedules.provider_id` → `users`

| 檔案 | 處數 |
|------|------|
| `MemberBookingController.php` | 19 |
| `ProviderBookingController.php` | 18 |
| `Notifications/Booking*Notification.php`（5 個） | 32 |
| `Notifications/ReviewReceivedNotification.php` | 1 |
| `BookingMessageController.php` | 2 |
| `CourseImageController.php` | 1 |
| `Console/Commands/CompleteFinishedBookings.php` | 1 |

**修法**：不需要逐一加 null 檢查。等 M1／M2 抽出 `BookingService` 時，在 Service 入口用 `findOrFail()` 或 `loadMissing()` 一次取得完整資料，再傳給後續邏輯。Notifications 是 queued 類別，修改時要遵守 CLAUDE.md「Queue 與自動部署」的規則。

---

## D. 聚合查詢 `first()`（P3）

`ReviewController.php:176,244-245`、`AdminReviewController.php:63-64`：`selectRaw('AVG(...)')...->first()`。聚合查詢一定回傳一列，實際上不會是 null。

**修法**：改用 `->value()` 或 `->toBase()->first()`，或在取值時加 `?->`。

## E. 時間欄位 `Carbon|null`（P3）

`Events/MessageSent.php:38`、`NotificationController.php:22`、`AuthController.php:67`，都是對 `created_at` 呼叫 `toISOString()` 或 `format()`。`created_at` 由 Eloquent 寫入，實際上不會是 null。

**修法**：用 `?->` 處理。
