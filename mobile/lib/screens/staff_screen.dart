import 'package:flutter/material.dart';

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
  String? _codeMobile;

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
      setState(() {
        _codeMobile = null;
        _session = session;
      });
    } on UdoApiException catch (error) {
      if (mounted) setState(() => _error = error.message);
    } finally {
      if (mounted) setState(() => _working = false);
    }
  }

  void _handleSignedOut(String? reason) {
    setState(() {
      _session = null;
      _error = reason;
      if (reason == null) {
        _mobile.clear();
      }
    });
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
        title: const Text(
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
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  const _WorkspaceBanner(),
                  const SizedBox(height: UdoTheme.space4),
                  Card(
                    child: Padding(
                      padding: const EdgeInsets.all(UdoTheme.space5),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: _signInContent(context),
                      ),
                    ),
                  ),
                ],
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
          'Staff sign-in',
          style: Theme.of(context).textTheme.headlineSmall,
        ),
      ),
      const SizedBox(height: UdoTheme.space3),
      if (widget.api.isConfigured) ...[
        const Text(
          UdoApi.otpSignInEnabled
              ? 'Use the sign-in code sent to your staff mobile number.'
              : 'Use your staff mobile number and password.',
          style: TextStyle(color: UdoTheme.muted),
        ),
        const SizedBox(height: UdoTheme.space5),
        if (_error != null) ...[
          UdoNotice(_error!, isError: true),
          const SizedBox(height: UdoTheme.space4),
        ],
        _signInForm(),
      ] else
        const UdoNotice('Staff sign-in is pending configuration.'),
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
              decoration: const InputDecoration(
                labelText: 'Staff mobile number',
                hintText: '10-digit number or +91…',
                prefixIcon: Icon(Icons.phone_outlined),
              ),
              validator: (value) {
                if (UdoApi.normalizeStaffMobile(value ?? '') == null) {
                  return 'Enter a 10-digit Indian mobile number or include the country code.';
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
                      ? 'Six-digit code'
                      : 'Password',
                  prefixIcon: const Icon(Icons.lock_outline),
                  suffixIcon: IconButton(
                    tooltip: _showPassword ? 'Hide password' : 'Show password',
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
                        UdoApi.normalizeStaffMobile(_mobile.text))
                      return null;
                    return RegExp(r'^\d{6}$').hasMatch(value ?? '')
                        ? null
                        : 'Enter the six-digit code.';
                  }
                  if ((value ?? '').isEmpty) {
                    return 'Enter your password.';
                  }
                  return null;
                },
              ),
            const SizedBox(height: UdoTheme.space5),
            FilledButton(
              onPressed: _working ? null : _signIn,
              child: _working
                  ? const Row(
                      mainAxisAlignment: MainAxisAlignment.center,
                      children: [
                        _BusyIndicator(),
                        SizedBox(width: UdoTheme.space3),
                        Text('Signing in…'),
                      ],
                    )
                  : Text(
                      UdoApi.otpSignInEnabled && _codeMobile == null
                          ? 'Send code'
                          : 'Sign in',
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
                child: const Text('Request a new code'),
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

class _WorkspaceBanner extends StatelessWidget {
  const _WorkspaceBanner();

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(UdoTheme.space5),
      decoration: BoxDecoration(
        color: UdoTheme.frame,
        borderRadius: BorderRadius.circular(UdoTheme.radius),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Text(
            'SALESPERSON WORKSPACE',
            style: TextStyle(
              color: Colors.white70,
              fontSize: 12,
              fontWeight: FontWeight.w700,
              letterSpacing: 1.2,
            ),
          ),
          const SizedBox(height: UdoTheme.space2),
          const Text(
            'Mahindra UDO Field Capture',
            style: TextStyle(
              color: Colors.white,
              fontSize: 22,
              fontWeight: FontWeight.w800,
            ),
          ),
          const SizedBox(height: 6),
          const Text(
            'Sign in to manage stand visits, display QR codes, and track your leads.',
            style: TextStyle(color: Colors.white70),
          ),
        ],
      ),
    );
  }
}
