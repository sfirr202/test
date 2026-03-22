bs_quiz_system フル機能版

同梱ファイル
- panel_controller.html
- panel_monitor.html
- panel_api.php

埋め込み済みキー
- monitor subscribe key:
dhHdPw.bVBfWg:yuIQBACOq-h5tDkPi1DAVbbmrDCJlFmsY8vsG8kBvKs

- api publish key:
dhHdPw.p0GOBg:49oGUpRr8fw4nL9MkSb182EE1ttNTpLv89_gUraEDVM

チャンネル
- quiz-monitor

配置想定
https://idservice.jp/bs_birthday/26.03/bs_quiz_system/

補足
- panel_api.php は SQLite3 で panel_state.sqlite を同階層に作成します
- 初回生成時に api.php?action=list から問題一覧を取得します
- monitor は interactionStep === 2 のとき出題中の問題を表示します
- Vue/Tailwind は CDN 開発版のままです

問題取得APIを https://idservice.jp/bs_birthday/26.03/quiz_manager/api.php?action=list に変更済みです。

修正内容:
- panel_monitor.html からタイトル / version / updated 表示を削除
- クイズAPIの data 配列が id 降順でも、id を見て正しく問題を割り当てるよう修正


追加修正:
- panel_api.php の問題取得を cURL/file_get_contents の両対応に修正
- panel_api.php?action=quiz_status で取得状況を確認可能
- panel_controller.html の問題参照を配列順ではなく quiz.id 参照に修正
- 管理画面に「問題再読込」ボタンを追加


追加修正 v4:
- 管理画面は初回表示時に自動で問題再読込を実行
- monitor の見出しを「出題中」→「問題」に変更
- monitor から「No. xx / カテゴリ」を削除
- monitor の問題文を1文字ずつ表示するタイピング演出を追加


追加修正 v5:
- monitor で最初に「問題」を大きく表示
- 同時に quiz_syutudai.mp3 を再生
- 再生後に問題文を1文字ずつ表示
- quiz_syutudai.mp3 を ZIP に同梱


追加修正 v6:
- monitor の音声再生を強化
  - audio要素の play に失敗した場合は new Audio() でも再試行
  - preload/load/volume/muted を明示
- controller に「すべてをリセット」ボタンを追加
  - panel_api.php?action=reset を呼んで盤面を初期化


追加修正 v7:
- panel_monitor.html に 20 秒カウントダウンを追加
- 問題文の1文字表示完了後にカウントダウン開始
- 0 到達後は 0 のまま待機
- 0 到達時に gong.mp3 を再生
- quiz_syutudai.mp3 / gong.mp3 は preload で事前読込


追加修正 v9:
- monitor は state と音声ファイルの読込完了後に表示
- 読込中は「読み込み中...」を表示
- controller の色選択ボタンに team01 / team02 / team03 / team04 を表示


追加修正 v10:
- monitor は音声ファイルにキャッシュ回避クエリを付与
- state と音声読込完了後に「画面を起動」ボタンを表示
- ボタンクリックで音声をアンロックしてから本画面を開始


追加修正 v11:
- quiz_remote.html を追加
- 司会者用スマホリモコンから monitor テロップ操作が可能
  - 正解
  - 不正解
  - 答えを表示
  - 答えを非表示
- panel_api.php に set_telop / clear_telop を追加
- panel_monitor.html にテロップ表示を追加


追加修正 v12:
- monitor テロップを分離
  - answerTelop
  - judgeTelop
- 答え表示と正解/不正解表示を同時に共存可能に変更
- monitor に team ごとの独立したスコア要素を追加
- remote から team01〜team04 のスコアを個別更新可能に変更


追加修正 v13:
- panel_monitor.html で judgeTelopType に応じて音声再生
  - correct -> seikai.mp3
  - incorrect -> fuseikai.mp3
- seikai.mp3 / fuseikai.mp3 を preload
- 画面起動時に両音声もアンロック
- ZIP に seikai.mp3 / fuseikai.mp3 を同梱

追加修正 v14:
- panel_monitor.html の問題表示枠を常時表示に変更


追加修正 v15:
- 早押しボタン機能を追加
- 追加ファイル
  - buzzer_admin.html
  - buzzer_button.html
  - buzzer_team01.html
  - buzzer_team02.html
  - buzzer_team03.html
  - buzzer_team04.html
  - button.mp3
- 早押しの流れ
  - ボタン端末 -> Ably(quiz-control) -> buzzer_admin.html
  - buzzer_admin.html -> panel_api.php -> SQLite
  - panel_api.php -> Ably(quiz-monitor) publish
  - panel_monitor.html / quiz_remote.html / panel_controller.html が反映
- panel_monitor.html
  - buzzer winner / team online / push status を表示
  - 早押し確定時に button.mp3 を再生
- ボタン端末
  - 押下時に button.mp3 を再生
- 注意
  - WebRTC ではなく、Ably を使ったリアルタイムボタン連携として実装
  - 既存キー制約に合わせた実装です


追加修正 v16:
- buzzer_admin.html を削除
- 早押しボタン管理を panel_controller.html 下部へ統合
- panel_monitor.html は早押しロック中 (回答中) にタイマーを停止
  - ロック解除後は残り秒数から再開

追加修正 v17:
- panel_controller.html の早押しボタン管理をパネル操作の右横ではなく下側に配置


追加修正 v19:
- 早押しボタンを WebRTC から Ably WebSocket に戻しました
- 処理の流れ
  - ボタン押下 -> ボタン端末が quiz-control に buzzer.press を publish
  - panel_monitor.html が即時反映
  - 同時にボタン端末が panel_api.php?action=buzzer_press に POST
  - panel_api.php が SQLite3 保存後 quiz-monitor に panel.updated を publish
  - panel_controller.html / quiz_remote.html / panel_monitor.html が get_state で同期
- quiz_remote.html
  - スコア操作を削除
  - 正解 / 不正解 / 答え表示 / 答え非表示のみ操作
- panel_controller.html
  - panel-grid と管理パネルを横並び
  - その下に buzzer-card-container を配置


追加修正 v20:
- quiz_remote.html
  - 早押し winnerTeam のカード枠を赤で強調
- panel_monitor.html
  - 正解 / 不正解 / 答え テロップにアニメーション演出を追加
  - seikai.mp3 / fuseikai.mp3 の再生処理を補強


追加修正 v21:
- 正解 / 不正解を同じ内容でも何度でも再表示できるように修正
  - judgeTelopNonce を追加して再発火判定
- 答えはアニメーション演出を外し、通常テロップ表示に戻しました
