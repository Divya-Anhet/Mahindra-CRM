import 'package:flutter/material.dart';

import '../api/udo_api.dart';
import '../ui/udo_notice.dart';
import '../ui/udo_theme.dart';

class StaffScreen extends StatefulWidget {
  const StaffScreen({super.key, required this.api});

  final UdoApi api;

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

  @override
  void dispose() {
    _mobile.dispose();
    _password.dispose();
    super.dispose();
  }

  Future<void> _signIn() async {
    if (_working || !_formKey.currentState!.validate()) return;

    final normalized = UdoApi.normalizeStaffMobile(_mobile.text)!;
    await _submit(() async {
      final session = await widget.api.signIn(normalized, _password.text);
      if (!mounted) return;
      _password.clear();
      _showPassword = false;
      _session = session;
    });
  }

  Future<void> _signOut(StaffSession session) async {
    await _submit(() async {
      await widget.api.signOut(session.token);
      if (!mounted) return;
      _mobile.clear();
      _session = null;
    });
  }

  Future<void> _submit(Future<void> Function() action) async {
    setState(() {
      _working = true;
      _error = null;
    });

    try {
      await action();
    } on UdoApiException catch (error) {
      if (mounted) _error = error.message;
    } finally {
      if (mounted) setState(() => _working = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final session = _session;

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
            child: ListView(
              padding: const EdgeInsets.all(UdoTheme.space4),
              children: [
                _WorkspaceBanner(signedIn: session != null),
                const SizedBox(height: UdoTheme.space4),
                Card(
                  child: Padding(
                    padding: const EdgeInsets.all(UdoTheme.space5),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        if (session == null)
                          ..._signInContent(context)
                        else
                          ..._profileContent(context, session),
                      ],
                    ),
                  ),
                ),
              ],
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
          'Use your staff mobile number and password.',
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

  List<Widget> _profileContent(BuildContext context, StaffSession session) {
    return [
      Semantics(
        header: true,
        child: Text(
          session.name,
          style: Theme.of(context).textTheme.headlineSmall,
        ),
      ),
      const SizedBox(height: UdoTheme.space4),
      _ProfileField(
        icon: Icons.badge_outlined,
        label: 'Role',
        value: session.role == 'admin' ? 'Admin / manager' : 'Salesperson',
      ),
      const Divider(color: UdoTheme.line),
      _ProfileField(
        icon: Icons.phone_outlined,
        label: 'Mobile number',
        value: session.mobile,
      ),
      const SizedBox(height: UdoTheme.space5),
      if (_error != null) ...[
        UdoNotice(_error!, isError: true),
        const SizedBox(height: UdoTheme.space4),
      ],
      OutlinedButton.icon(
        onPressed: _working ? null : () => _signOut(session),
        icon: _working ? const _BusyIndicator() : const Icon(Icons.logout),
        label: Text(_working ? 'Signing out…' : 'Sign out'),
      ),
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
                helperText: 'Enter 10-digit Indian mobile or +91 E.164 format.',
              ),
              validator: (value) =>
                  UdoApi.normalizeStaffMobile(value ?? '') != null ? null : 'Enter a 10-digit Indian mobile number or include the country code.',
            ),
            const SizedBox(height: UdoTheme.space4),
            TextFormField(
              controller: _password,
              obscureText: !_showPassword,
              autofillHints: const [AutofillHints.password],
              decoration: InputDecoration(
                labelText: 'Password',
                suffixIcon: IconButton(
                  tooltip: _showPassword ? 'Hide password' : 'Show password',
                  onPressed: () =>
                      setState(() => _showPassword = !_showPassword),
                  icon: Icon(
                    _showPassword
                        ? Icons.visibility_off_outlined
                        : Icons.visibility_outlined,
                  ),
                ),
              ),
              validator: (value) =>
                  (value ?? '').isEmpty ? 'Enter your password.' : null,
              onFieldSubmitted: (_) => _signIn(),
            ),
            const SizedBox(height: UdoTheme.space5),
            FilledButton.icon(
              onPressed: _working ? null : _signIn,
              icon: _working
                  ? const _BusyIndicator()
                  : const Icon(Icons.arrow_forward),
              label: Text(_working ? 'Signing in…' : 'Sign in'),
            ),
          ],
        ),
      ),
    );
  }
}

class _WorkspaceBanner extends StatelessWidget {
  const _WorkspaceBanner({required this.signedIn});

  final bool signedIn;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(UdoTheme.space5),
      decoration: BoxDecoration(
        borderRadius: BorderRadius.circular(UdoTheme.radius),
        gradient: const LinearGradient(
          begin: Alignment.bottomLeft,
          end: Alignment.topRight,
          colors: [UdoTheme.frame, Color(0xff4b2933)],
        ),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const SizedBox(
            width: 40,
            height: 3,
            child: ColoredBox(color: Color(0xfff04c62)),
          ),
          const SizedBox(height: UdoTheme.space3),
          Semantics(
            header: signedIn,
            child: Text(
              signedIn ? 'Profile' : 'UDO lead management',
              style: const TextStyle(
                color: Colors.white,
                fontSize: 27,
                height: 1.12,
                fontWeight: FontWeight.w800,
                letterSpacing: -.7,
              ),
            ),
          ),
        ],
      ),
    );
  }
}

class _ProfileField extends StatelessWidget {
  const _ProfileField({
    required this.icon,
    required this.label,
    required this.value,
  });

  final IconData icon;
  final String label;
  final String value;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: UdoTheme.space2),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          ExcludeSemantics(child: Icon(icon, color: UdoTheme.accent)),
          const SizedBox(width: UdoTheme.space3),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(label, style: const TextStyle(color: UdoTheme.muted)),
                Text(
                  value,
                  style: const TextStyle(fontWeight: FontWeight.w700),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _BusyIndicator extends StatelessWidget {
  const _BusyIndicator();

  @override
  Widget build(BuildContext context) {
    return const SizedBox.square(
      dimension: 16,
      child: CircularProgressIndicator(strokeWidth: 2),
    );
  }
}
