import 'package:flutter/material.dart';

import '../ui/language.dart';

import 'package:flutter/services.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import '../api/udo_api.dart';
import '../ui/udo_notice.dart';
import '../ui/udo_theme.dart';
import 'home_shell.dart';

class StaffScreen extends StatefulWidget {
  const StaffScreen({
    super.key,
    required this.api,
    this.leadsPollInterval = const Duration(seconds: 15),
  });

  final UdoApi api;
  final Duration? leadsPollInterval;

  @override
  State<StaffScreen> createState() => _StaffScreenState();
}

class _StaffScreenState extends State<StaffScreen> {
  final _formKey = GlobalKey<FormState>();
  final _mobile = TextEditingController();
  final _password = TextEditingController();
  StaffSession? _session;
  String? _error;
  bool _working = false;
  bool _showPassword = false;
  bool _restoring = false;
  bool _clearingSession = false;
  String? _restoreError;
  String? _codeMobile;

  static const _storage = FlutterSecureStorage();
  String get _sessionKey => 'udo.session:${widget.api.baseUrl}';

  @override
  void initState() {
    super.initState();
    if (widget.api.isConfigured) _restoreSession();
  }

  Future<void> _restoreSession() async {
    setState(() {
      _restoring = true;
      _restoreError = null;
    });

    try {
      final token = await _storage.read(key: _sessionKey);
      if (!mounted || token == null || token.isEmpty) return;

      try {
        final session = await widget.api.restoreSession(token);
        if (session.role != 'salesperson') {
          throw const UdoApiException('Please sign in again.', 403);
        }
        if (mounted) setState(() => _session = session);
      } on UdoApiException catch (error) {
        if (error.status == 401 || error.status == 403) {
          await _storage.delete(key: _sessionKey);
          if (mounted) setState(() => _error = error.message);
        } else if (mounted) {
          setState(() => _restoreError = error.message);
        }
      }
    } on PlatformException {
      if (mounted) {
        setState(
          () => _restoreError = context.tr(
            'Could not restore your saved sign-in.',
          ),
        );
      }
    } finally {
      if (mounted) setState(() => _restoring = false);
    }
  }

  @override
  void dispose() {
    _mobile.dispose();
    _password.dispose();
    super.dispose();
  }

  Future<void> _signIn() async {
    if (_working || !_formKey.currentState!.validate()) return;

    final normalized = UdoApi.normalizeStaffMobile(_mobile.text)!;
    setState(() {
      _working = true;
      _error = null;
    });

    try {
      if (UdoApi.otpSignInEnabled && _codeMobile != normalized) {
        await widget.api.requestSignInCode(normalized);
        if (!mounted) return;
        _password.clear();
        setState(() => _codeMobile = normalized);
        return;
      }
      final session = UdoApi.otpSignInEnabled
          ? await widget.api.verifySignInCode(normalized, _password.text)
          : await widget.api.signIn(normalized, _password.text);
      if (!mounted) return;
      _password.clear();
      _showPassword = false;
      if (session.role != 'salesperson') {
        throw const UdoApiException('Invalid mobile number or password.', 403);
      }
      await _storage.write(key: _sessionKey, value: session.token);
      if (!mounted) return;
      setState(() {
        _codeMobile = null;
        _session = session;
      });
    } on PlatformException {
      if (mounted) {
        setState(
          () => _error = context.tr(
            'Could not save your sign-in securely. Try again.',
          ),
        );
      }
    } on UdoApiException catch (error) {
      if (mounted) {
        setState(
          () => _error = error.status == 403
              ? context.tr('Invalid mobile number or password.')
              : error.message,
        );
      }
    } finally {
      if (mounted) setState(() => _working = false);
    }
  }

  Future<void> _handleSignedOut(String? reason) async {
    if (!mounted || _clearingSession || _session == null) return;
    Navigator.of(context).popUntil((route) => route.isFirst);
    setState(() {
      _clearingSession = true;
      _session = null;
      _error = reason;
      if (reason == null) _mobile.clear();
    });

    try {
      await _storage.delete(key: _sessionKey);
    } on PlatformException {
      if (mounted) {
        setState(
          () => _error = context.tr(
            'Could not remove the saved sign-in from this device.',
          ),
        );
      }
    } finally {
      if (mounted) setState(() => _clearingSession = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final session = _session;
    if (session != null) {
      return HomeShell(
        api: widget.api,
        session: session,
        onSignedOut: _handleSignedOut,
        leadsPollInterval: widget.leadsPollInterval,
      );
    }

    return Scaffold(
      appBar: AppBar(
        title: Text(
          'CAI Mahindra',
          style: TextStyle(fontWeight: FontWeight.w800),
        ),
        actions: const [
          Padding(
            padding: EdgeInsets.symmetric(horizontal: UdoTheme.space5),
            child: Center(
              child: Text(
                'UDO',
                style: TextStyle(
                  color: UdoTheme.accent,
                  letterSpacing: 1.5,
                  fontWeight: FontWeight.w800,
                ),
              ),
            ),
          ),
        ],
      ),
      body: SafeArea(
        child: Center(
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 520),
            child: SingleChildScrollView(
              padding: const EdgeInsets.all(UdoTheme.space4),
              child: Card(
                child: Padding(
                  padding: const EdgeInsets.all(UdoTheme.space5),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: _signInContent(context),
                  ),
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }

  List<Widget> _signInContent(BuildContext context) {
    return [
      Semantics(
        header: true,
        child: Text(
          context.tr('Sign-in'),
          style: Theme.of(context).textTheme.headlineSmall,
        ),
      ),
      const SizedBox(height: UdoTheme.space3),
      if (_restoring || _clearingSession)
        LinearProgressIndicator(semanticsLabel: context.tr('Checking sign-in'))
      else if (_restoreError case final error?) ...[
        UdoNotice(error, isError: true),
        TextButton(
          onPressed: _restoreSession,
          child: Text(context.tr('Retry')),
        ),
      ] else if (widget.api.isConfigured) ...[
        Text(
          UdoApi.otpSignInEnabled
              ? context.tr('Use the sign-in code sent to your mobile number.')
              : context.tr('Sign in with your mobile number and password.'),
          style: TextStyle(color: UdoTheme.muted),
        ),
        const SizedBox(height: UdoTheme.space5),
        if (_error != null) ...[
          UdoNotice(_error!, isError: true),
          const SizedBox(height: UdoTheme.space4),
        ],
        _signInForm(),
      ] else
        UdoNotice(context.tr('Sign-in is pending configuration.')),
    ];
  }

  Widget _signInForm() {
    return AutofillGroup(
      onDisposeAction: AutofillContextAction.cancel,
      child: Form(
        key: _formKey,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            TextFormField(
              controller: _mobile,
              keyboardType: TextInputType.phone,
              autofillHints: const [AutofillHints.username],
              textInputAction: TextInputAction.next,
              decoration: InputDecoration(
                labelText: context.tr('Mobile number'),
                hintText: context.tr('10-digit number or +91…'),
                prefixIcon: Icon(Icons.phone_outlined),
              ),
              validator: (value) {
                if (UdoApi.normalizeStaffMobile(value ?? '') == null) {
                  return context.tr(
                    'Enter a 10-digit Indian mobile number or include the country code.',
                  );
                }
                return null;
              },
            ),
            const SizedBox(height: UdoTheme.space4),
            if (!UdoApi.otpSignInEnabled || _codeMobile != null)
              TextFormField(
                controller: _password,
                obscureText: !_showPassword,
                keyboardType: UdoApi.otpSignInEnabled
                    ? TextInputType.number
                    : null,
                autofillHints: const [
                  UdoApi.otpSignInEnabled
                      ? AutofillHints.oneTimeCode
                      : AutofillHints.password,
                ],
                textInputAction: TextInputAction.done,
                onFieldSubmitted: (_) => _signIn(),
                decoration: InputDecoration(
                  labelText: UdoApi.otpSignInEnabled
                      ? context.tr('Six-digit code')
                      : context.tr('Password'),
                  prefixIcon: const Icon(Icons.lock_outline),
                  suffixIcon: IconButton(
                    tooltip: _showPassword
                        ? context.tr('Hide password')
                        : context.tr('Show password'),
                    onPressed: () =>
                        setState(() => _showPassword = !_showPassword),
                    icon: Icon(
                      _showPassword ? Icons.visibility_off : Icons.visibility,
                    ),
                  ),
                ),
                validator: (value) {
                  if (UdoApi.otpSignInEnabled) {
                    if (_codeMobile !=
                        UdoApi.normalizeStaffMobile(_mobile.text)) {
                      return null;
                    }
                    return RegExp(r'^\d{6}$').hasMatch(value ?? '')
                        ? null
                        : context.tr('Enter the six-digit code.');
                  }
                  if ((value ?? '').isEmpty) {
                    return context.tr('Enter your password.');
                  }
                  return null;
                },
              ),
            const SizedBox(height: UdoTheme.space5),
            FilledButton(
              onPressed: _working ? null : _signIn,
              child: _working
                  ? Row(
                      mainAxisAlignment: MainAxisAlignment.center,
                      children: [
                        _BusyIndicator(),
                        SizedBox(width: UdoTheme.space3),
                        Text(context.tr('Signing in…')),
                      ],
                    )
                  : Text(
                      UdoApi.otpSignInEnabled && _codeMobile == null
                          ? context.tr('Send code')
                          : context.tr('Sign in'),
                    ),
            ),
            if (UdoApi.otpSignInEnabled && _codeMobile != null)
              TextButton(
                onPressed: _working
                    ? null
                    : () => setState(() {
                        _password.clear();
                        _codeMobile = null;
                      }),
                child: Text(context.tr('Request a new code')),
              ),
          ],
        ),
      ),
    );
  }
}

class _BusyIndicator extends StatelessWidget {
  const _BusyIndicator();

  @override
  Widget build(BuildContext context) {
    return const SizedBox(
      width: 18,
      height: 18,
      child: CircularProgressIndicator(strokeWidth: 2.2),
    );
  }
}
