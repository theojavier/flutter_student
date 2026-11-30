import 'dart:async';

import '../services/laravel_session.dart';

class SessionGuard {
  static const maxAge = Duration(hours: 6);

  static Timer? _timer;
  static bool expired = false;

  static Future<bool> signOutIfExpired() async {
    final session = LaravelSessionStore.current.value;
    if (session == null) return false;
    if (DateTime.now().difference(session.loginTime) < maxAge) {
      return false;
    }

    if (LaravelSessionStore.uid != session.uid) return false;
    await signOut(expiry: true);
    return true;
  }

  static Future<void> watch({required void Function() onExpired}) async {
    expired = false;
    _timer?.cancel();

    final session = LaravelSessionStore.current.value;
    if (session == null) return;
    final remaining = maxAge - DateTime.now().difference(session.loginTime);

    Future<void> expire() async {
      if (LaravelSessionStore.uid != session.uid) return;
      await signOut(expiry: true);
      onExpired();
    }

    if (remaining <= Duration.zero) {
      await expire();
    } else {
      _timer = Timer(remaining, () => unawaited(expire()));
    }
  }

  static Future<void> signOut({bool expiry = false}) async {
    expired = expiry;
    _timer?.cancel();
    _timer = null;
    await LaravelSessionStore.signOut();
  }

  static void cancelTimer() {
    _timer?.cancel();
    _timer = null;
  }
}
